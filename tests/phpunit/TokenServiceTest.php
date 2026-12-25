<?php
/**
 * Quote\TokenService: accept tokens, stored as hashes, constant-time find, revoked on resend (SPEC §6.6, §9).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Accept\AcceptPage;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\TokenService;
use WP_Error;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test setup on our own tables.

/**
 * Covers SPEC §9 Quote\TokenService and F4, F5, F7.
 */
class TokenServiceTest extends WP_UnitTestCase {

	/**
	 * The repository under test.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * The service under test.
	 *
	 * @var TokenService
	 */
	private $tokens;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		Lifecycle::install();
		$wpdb->query( 'DELETE FROM ' . Lifecycle::lines_table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::quotes_table() );
		$this->repository = new Repository();
		$this->tokens     = new TokenService( $this->repository );
	}

	private function quote_id(): int {
		$id = $this->repository->create(
			array(
				'name'     => 'Grace Hopper',
				'email'    => 'grace@example.com',
				'currency' => 'USD',
			),
			array()
		);
		$this->assertIsInt( $id );
		return $id;
	}

	public function test_issue_returns_43_base64url_characters_that_decode_to_32_bytes() {
		$token = $this->tokens->issue( $this->quote_id() );
		$this->assertIsString( $token );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}\z/', $token );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Checking the token's encoding, not hiding code.
		$this->assertSame( 32, strlen( base64_decode( strtr( $token, '-_', '+/' ) . '=', true ) ) );
	}

	public function test_only_the_sha256_hash_is_stored_never_the_token() {
		$id    = $this->quote_id();
		$token = $this->tokens->issue( $id );
		$row   = $this->repository->get( $id );
		$this->assertSame( hash( 'sha256', $token ), $row['token_hash'] );
		foreach ( $row as $value ) {
			$this->assertNotSame( $token, $value );
		}
	}

	public function test_find_returns_the_quote_for_its_token() {
		$id    = $this->quote_id();
		$token = $this->tokens->issue( $id );
		$this->assertSame( $id, $this->tokens->find( $token )['id'] );
	}

	public function test_find_returns_null_for_wrong_and_malformed_tokens() {
		$this->tokens->issue( $this->quote_id() );
		$this->assertNull( $this->tokens->find( str_repeat( 'A', 43 ) ) );
		$this->assertNull( $this->tokens->find( '' ) );
		$this->assertNull( $this->tokens->find( str_repeat( 'A', 44 ) ) );
		$this->assertNull( $this->tokens->find( str_repeat( 'A', 42 ) . '/' ) );
	}

	public function test_right_wrong_and_malformed_tokens_each_make_exactly_one_query() {
		global $wpdb;
		$token = $this->tokens->issue( $this->quote_id() );
		$cases = array( $token, str_repeat( 'A', 43 ), str_repeat( 'A', 44 ), '' );
		foreach ( $cases as $case ) {
			$before = $wpdb->num_queries;
			$this->tokens->find( $case );
			$this->assertSame( 1, $wpdb->num_queries - $before );
		}
	}

	public function test_issuing_again_revokes_the_first_token() {
		$id     = $this->quote_id();
		$first  = $this->tokens->issue( $id );
		$second = $this->tokens->issue( $id );
		$this->assertNull( $this->tokens->find( $first ) );
		$this->assertSame( $id, $this->tokens->find( $second )['id'] );
	}

	public function test_after_a_resend_the_old_link_renders_the_generic_page() {
		$id = $this->quote_id();
		$this->repository->update(
			$id,
			array(
				'status'      => 'sent',
				'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$first = $this->tokens->issue( $id );
		$this->tokens->issue( $id );
		$this->assertSame( AcceptPage::generic(), AcceptPage::render( $first ) );
	}

	public function test_revoke_stops_the_current_token() {
		$id    = $this->quote_id();
		$token = $this->tokens->issue( $id );
		$this->assertTrue( $this->tokens->revoke( $id ) );
		$this->assertNull( $this->tokens->find( $token ) );
		$this->assertNull( $this->repository->get( $id )['token_hash'] );
	}

	public function test_issue_for_a_missing_quote_returns_an_error() {
		$result = $this->tokens->issue( 999999 );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfquote_not_found', $result->get_error_code() );
	}

	public function test_no_repeats_over_100_issues() {
		$first  = $this->quote_id();
		$second = $this->quote_id();
		$seen   = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$seen[ $this->tokens->issue( $first ) ]  = true;
			$seen[ $this->tokens->issue( $second ) ] = true;
		}
		$this->assertCount( 100, $seen );
	}
}
