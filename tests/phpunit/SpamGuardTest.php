<?php
/**
 * Request\SpamGuard: honeypot, timing, signed token, rate limit, counters (SPEC §9, F2).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Request\SpamGuard;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test setup on options.

/**
 * Covers SPEC §9 Request\SpamGuard and F2, Must never 1 and 7.
 */
class SpamGuardTest extends WP_UnitTestCase {

	/**
	 * The guard under test.
	 *
	 * @var SpamGuard
	 */
	private $guard;

	public function set_up() {
		parent::set_up();
		$this->guard = new SpamGuard();
		Lifecycle::set_state( 'spam_counts', null );
	}

	private function input( int $age = 10, array $extra = array() ): array {
		$now = 1800000000;
		return array_merge( array( 'form_token' => $this->guard->issue_token( $now - $age ) ), $extra );
	}

	public function test_a_fresh_token_with_empty_honeypot_passes() {
		$this->assertSame( '', $this->guard->check( $this->input( 10, array( $this->guard->honeypot_name() => ' ' ) ), 'a@example.com', '1.2.3.4', 1800000000 ) );
	}

	public function test_filled_honeypot_is_refused() {
		$input = $this->input( 10, array( $this->guard->honeypot_name() => 'x' ) );
		$this->assertSame( 'honeypot', $this->guard->check( $input, 'a@example.com', '1.2.3.4', 1800000000 ) );
	}

	public function test_two_seconds_is_too_fast() {
		$this->assertSame( 'too_fast', $this->guard->check( $this->input( 2 ), 'a@example.com', '', 1800000000 ) );
	}

	public function test_bad_tokens() {
		$now   = 1800000000;
		$good  = $this->guard->issue_token( $now - 10 );
		$flip  = substr( $good, 0, -1 ) . ( '0' === substr( $good, -1 ) ? '1' : '0' );
		$cases = array(
			'missing'  => array(),
			'tampered' => array( 'form_token' => $flip ),
			'old'      => array( 'form_token' => $this->guard->issue_token( $now - 25 * HOUR_IN_SECONDS ) ),
			'future'   => array( 'form_token' => $this->guard->issue_token( $now + 100 ) ),
			'array'    => array( 'form_token' => array( 'x' ) ),
		);
		foreach ( $cases as $name => $input ) {
			$this->assertSame( 'bad_token', $this->guard->check( $input, 'a@example.com', '', $now ), $name );
		}
	}

	public function test_rate_limit_by_email_any_case() {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->guard->record( 'Ann@Example.com', '10.0.0.' . $i );
		}
		$this->assertSame( 'rate_limit', $this->guard->check( $this->input(), ' ann@example.COM ', '9.9.9.9', 1800000000 ) );
		$this->assertSame( '', $this->guard->check( $this->input(), 'bob@example.com', '9.9.9.9', 1800000000 ) );
	}

	public function test_rate_limit_by_ip() {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->guard->record( "u$i@example.com", '7.7.7.7' );
		}
		$this->assertSame( 'rate_limit', $this->guard->check( $this->input(), 'new@example.com', '7.7.7.7', 1800000000 ) );
		$this->assertSame( '', $this->guard->check( $this->input(), 'new@example.com', '', 1800000000 ) );
	}

	public function test_seen_after_a_recorded_request() {
		$this->assertFalse( $this->guard->seen( 'cy@example.com' ) );
		$this->guard->record( 'Cy@Example.com', '' );
		$this->assertTrue( $this->guard->seen( 'cy@example.com' ) );
	}

	public function test_rate_limit_ends_when_the_transient_expires() {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->guard->record( 'ann@example.com', '' );
		}
		$this->assertSame( 'rate_limit', $this->guard->check( $this->input(), 'ann@example.com', '', 1800000000 ) );
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_%perfquote\_rl\_%'" );
		wp_cache_flush();
		$this->assertSame( '', $this->guard->check( $this->input(), 'ann@example.com', '', 1800000000 ) );
	}

	public function test_refusals_are_counted_and_nothing_personal_is_stored() {
		$this->guard->check( array(), 'secret@example.com', '8.8.4.4', 1800000000 );
		$this->guard->check( $this->input( 1 ), 'secret@example.com', '8.8.4.4', 1800000000 );
		$this->guard->check( $this->input( 1 ), 'secret@example.com', '8.8.4.4', 1800000000 );
		$this->assertSame(
			array(
				'honeypot'   => 0,
				'bad_token'  => 1,
				'too_fast'   => 2,
				'rate_limit' => 0,
			),
			$this->guard->counts()
		);
		$this->guard->record( 'secret@example.com', '8.8.4.4' );
		global $wpdb;
		$dump = implode( ' ', $wpdb->get_col( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE 'perfquote\_%' OR option_name LIKE '\_transient\_perfquote%'" ) );
		$this->assertStringNotContainsString( 'secret@example.com', $dump );
		$this->assertStringNotContainsString( '8.8.4.4', $dump );
		$this->assertStringNotContainsString( $this->input()['form_token'], $dump );
	}

	public function test_honeypot_name_is_stable_and_follows_the_salt() {
		$name = $this->guard->honeypot_name();
		$this->assertSame( $name, $this->guard->honeypot_name() );
		$filter = static function () {
			return 'another-salt';
		};
		add_filter( 'salt', $filter );
		$this->assertNotSame( $name, $this->guard->honeypot_name() );
		remove_filter( 'salt', $filter );
	}

	/**
	 * No cookie and no outside request.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_no_cookie_and_no_http_request() {
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$calls ) {
				++$calls;
				return new \WP_Error( 'blocked' );
			}
		);
		$this->guard->check( array( 'form_token' => $this->guard->issue_token() ), 'a@example.com', '1.1.1.1' );
		$this->assertSame( 0, $calls );
		foreach ( function_exists( 'xdebug_get_headers' ) ? xdebug_get_headers() : array() as $header ) {
			$this->assertStringNotContainsStringIgnoringCase( 'Set-Cookie', $header );
		}
		foreach ( headers_list() as $header ) {
			$this->assertStringNotContainsStringIgnoringCase( 'Set-Cookie', $header );
		}
	}
}
