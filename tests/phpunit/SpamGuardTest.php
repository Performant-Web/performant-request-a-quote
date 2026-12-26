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
	 * No cookie and no outside request, through the whole check() path (rate-limit read included).
	 *
	 * The cookie checks use WordPress hooks and $_COOKIE, so they run the same with or without Xdebug.
	 * The header lists are extra checks only.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_no_cookie_and_no_http_request() {
		$now     = 1800000000;
		$calls   = 0;
		$cookies = $_COOKIE;
		$set     = array();
		add_filter(
			'pre_http_request',
			static function () use ( &$calls ) {
				++$calls;
				return new \WP_Error( 'blocked' );
			}
		);
		add_action(
			'set_auth_cookie',
			static function () use ( &$set ) {
				$set[] = 'set_auth_cookie';
			}
		);
		add_action(
			'set_logged_in_cookie',
			static function () use ( &$set ) {
				$set[] = 'set_logged_in_cookie';
			}
		);
		add_filter(
			'wp_headers',
			static function ( $headers ) use ( &$set ) {
				foreach ( array_keys( (array) $headers ) as $name ) {
					if ( 0 === strcasecmp( 'Set-Cookie', (string) $name ) ) {
						$set[] = 'wp_headers Set-Cookie';
					}
				}
				return $headers;
			}
		);
		$input  = array( 'form_token' => $this->guard->issue_token( $now - 10 ) );
		$result = $this->guard->check( $input, 'a@example.com', '1.1.1.1', $now );
		// '' means every check passed, so the rate-limit read ran; a too_fast or bad_token stop would fail here.
		$this->assertSame( '', $result );
		$this->guard->record( 'a@example.com', '1.1.1.1' );
		$this->assertTrue( $this->guard->seen( 'a@example.com' ) );
		$this->assertSame( 0, $calls );
		$this->assertSame( array(), $set );
		$this->assertSame( $cookies, $_COOKIE );
		// Closures left in $wp_filter break PHPUnit's isolated-process serialization, so drop the hooks here.
		remove_all_filters( 'pre_http_request' );
		remove_all_actions( 'set_auth_cookie' );
		remove_all_actions( 'set_logged_in_cookie' );
		remove_all_filters( 'wp_headers' );
		foreach ( function_exists( 'xdebug_get_headers' ) ? xdebug_get_headers() : array() as $header ) {
			$this->assertStringNotContainsStringIgnoringCase( 'Set-Cookie', $header );
		}
		foreach ( headers_list() as $header ) {
			$this->assertStringNotContainsStringIgnoringCase( 'Set-Cookie', $header );
		}
	}

	/**
	 * The CLI keeps no header list (headers_list() stays empty after setcookie()), so the source is checked too.
	 */
	public function test_guard_source_calls_no_cookie_or_header_function() {
		$this->assertSame( array(), $this->cookie_or_header_calls(), 'SpamGuard calls a cookie or header function' );
	}

	/**
	 * Names of cookie or header functions called in SpamGuard's own source. Works the same in every environment.
	 *
	 * @return string[]
	 */
	private function cookie_or_header_calls(): array {
		$file   = ( new \ReflectionClass( SpamGuard::class ) )->getFileName();
		$source = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads our own source file.
		$banned = array( 'setcookie', 'setrawcookie', 'header', 'wp_set_auth_cookie', 'wp_clear_auth_cookie' );
		$found  = array();
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && T_STRING === $token[0] && in_array( strtolower( $token[1] ), $banned, true ) ) {
				$found[] = $token[1];
			}
		}
		return $found;
	}
}
