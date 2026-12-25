<?php
/**
 * Accept tokens: issued, stored only as a SHA-256 hash, checked in constant time, revoked on resend (SPEC §6.6, §9).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Quote;

use WP_Error;

/**
 * The token itself is returned once by issue() and never stored, logged or kept in last_error.
 */
class TokenService {

	const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}\z/';

	/**
	 * Looked up in place of a malformed token, so it costs the same single query as a well-formed one.
	 */
	const DUMMY_TOKEN = '0000000000000000000000000000000000000000000';

	/**
	 * The repository that holds the hash.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Builds a service.
	 *
	 * @param Repository $repository Quote store.
	 */
	public function __construct( Repository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Issue a new token for a quote. Replaces any earlier hash, so the old link stops working (F4).
	 *
	 * @param int $quote_id Quote id.
	 * @return string|WP_Error The token (43 base64url characters), or an error.
	 */
	public function issue( int $quote_id ) {
		if ( null === $this->repository->get( $quote_id ) ) {
			return new WP_Error( 'perfquote_not_found', __( 'That quote could not be found.', 'performant-request-a-quote' ) );
		}
		// base64url, not hiding code: a URL-safe form of 32 random bytes, 43 characters without padding.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$token = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
		if ( ! $this->repository->update( $quote_id, array( 'token_hash' => $this->hash( $token ) ) ) ) {
			return new WP_Error( 'perfquote_db', __( 'The accept link could not be created.', 'performant-request-a-quote' ) );
		}
		return $token;
	}

	/**
	 * The quote this token opens, whatever its status; null for a wrong, malformed or revoked token.
	 *
	 * @param string $token Token from the accept link.
	 * @return array<string,mixed>|null
	 */
	public function find( string $token ): ?array {
		$well_formed = 1 === preg_match( self::TOKEN_PATTERN, $token );
		$hash        = $this->hash( $well_formed ? $token : self::DUMMY_TOKEN );
		$row         = $this->repository->find_by_token_hash( $hash );
		if ( ! $well_formed || null === $row || ! hash_equals( (string) $row['token_hash'], $hash ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * Revoke a quote's link, as the eraser does (F7). A declined or closed quote keeps its status for the page.
	 *
	 * @param int $quote_id Quote id.
	 */
	public function revoke( int $quote_id ): bool {
		return $this->repository->update( $quote_id, array( 'token_hash' => null ) );
	}

	/**
	 * The SHA-256 hex digest of a token; the only form that is stored.
	 *
	 * @param string $token Token.
	 */
	public function hash( string $token ): string {
		return hash( 'sha256', $token );
	}
}
