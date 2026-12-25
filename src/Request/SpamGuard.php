<?php
/**
 * Request\SpamGuard: honeypot, timing, signed form token and rate limit (SPEC §9, F2).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Request;

use Performant\RequestAQuote\Lifecycle;

/**
 * Decides whether a request-form submission looks like a bot. Sets no cookie, calls no outside service.
 * Refusals are kept as four counters only: no email, IP or token is stored.
 */
final class SpamGuard {

	const REASONS    = array( 'honeypot', 'bad_token', 'too_fast', 'rate_limit' );
	const MIN_AGE    = 3;
	const LIMIT      = 5;
	const WINDOW     = HOUR_IN_SECONDS;
	const FIELD      = 'form_token';
	const KEY_PREFIX = 'perfquote_rl_';

	/**
	 * A signed token: "{issued}.{signature}". Nothing is stored.
	 *
	 * @param int|null $now Unix time; defaults to now.
	 */
	public function issue_token( ?int $now = null ): string {
		$issued = null === $now ? time() : $now;
		return $issued . '.' . $this->sign( $issued );
	}

	/**
	 * The honeypot field name: stable per site, different between sites.
	 */
	public function honeypot_name(): string {
		return 'perfquote_' . substr( wp_hash( 'perfquote_honeypot' ), 0, 8 );
	}

	/**
	 * Run the four checks in order. Returns '' when all pass, else the first failing reason (counted).
	 *
	 * @param array<string,mixed> $input Submitted fields.
	 * @param string              $email Email on the request.
	 * @param string              $ip    Visitor IP (may be empty).
	 * @param int|null            $now   Unix time; defaults to now.
	 */
	public function check( array $input, string $email, string $ip, ?int $now = null ): string {
		$now    = null === $now ? time() : $now;
		$reason = $this->first_failure( $input, $email, $ip, $now );
		if ( '' !== $reason ) {
			$this->count( $reason );
		}
		return $reason;
	}

	/**
	 * Count one stored request against the email and the IP. Called by the form handler after a quote is stored.
	 *
	 * @param string $email Email on the request.
	 * @param string $ip    Visitor IP (may be empty).
	 */
	public function record( string $email, string $ip ): void {
		foreach ( $this->keys( $email, $ip ) as $key ) {
			$now   = time();
			$entry = $this->entry( $key );
			if ( null === $entry ) {
				$entry = array( 0, $now );
			}
			$left = max( 1, $entry[1] + self::WINDOW - $now );
			set_transient( $key, array( $entry[0] + 1, $entry[1] ), $left );
		}
	}

	/**
	 * Whether a request from this email was stored within the rate-limit window. Read after check(), it costs no query.
	 *
	 * @param string $email Email on the request.
	 */
	public function seen( string $email ): bool {
		return null !== $this->entry( $this->keys( $email, '' )[0] );
	}

	/**
	 * The four refusal counts.
	 *
	 * @return array<string,int>
	 */
	public function counts(): array {
		$stored = Lifecycle::state()['spam_counts'] ?? array();
		$stored = is_array( $stored ) ? $stored : array();
		$counts = array();
		foreach ( self::REASONS as $reason ) {
			$counts[ $reason ] = (int) ( $stored[ $reason ] ?? 0 );
		}
		return $counts;
	}

	/**
	 * The first failing reason, or ''.
	 *
	 * @param array<string,mixed> $input Submitted fields.
	 * @param string              $email Email.
	 * @param string              $ip    IP.
	 * @param int                 $now   Unix time.
	 */
	private function first_failure( array $input, string $email, string $ip, int $now ): string {
		$trap = $input[ $this->honeypot_name() ] ?? '';
		if ( is_array( $trap ) || '' !== trim( (string) $trap ) ) {
			return 'honeypot';
		}
		$issued = $this->verify( $input[ self::FIELD ] ?? '', $now );
		if ( null === $issued ) {
			return 'bad_token';
		}
		if ( $now - $issued < self::MIN_AGE ) {
			return 'too_fast';
		}
		foreach ( $this->keys( $email, $ip ) as $key ) {
			$entry = $this->entry( $key );
			if ( null !== $entry && $entry[0] >= self::LIMIT ) {
				return 'rate_limit';
			}
		}
		return '';
	}

	/**
	 * The issue time of a valid token, else null.
	 *
	 * @param mixed $token Submitted value.
	 * @param int   $now   Unix time.
	 */
	private function verify( $token, int $now ): ?int {
		if ( ! is_string( $token ) || ! preg_match( '/^(\d{1,12})\.([0-9a-f]{64})$/', $token, $m ) ) {
			return null;
		}
		$issued = (int) $m[1];
		if ( ! hash_equals( $this->sign( $issued ), $m[2] ) || $issued > $now || $now - $issued > DAY_IN_SECONDS ) {
			return null;
		}
		return $issued;
	}

	/**
	 * HMAC of an issue time.
	 *
	 * @param int $issued Unix time.
	 */
	private function sign( int $issued ): string {
		return hash_hmac( 'sha256', 'perfquote_form|' . $issued, wp_salt( 'nonce' ) );
	}

	/**
	 * Transient keys for the email and, when known, the IP.
	 *
	 * @param string $email Email.
	 * @param string $ip    IP.
	 * @return string[]
	 */
	private function keys( string $email, string $ip ): array {
		$keys = array( $this->key( 'e|' . strtolower( trim( $email ) ) ) );
		if ( '' !== $ip ) {
			$keys[] = $this->key( 'i|' . $ip );
		}
		return $keys;
	}

	/**
	 * Transient key for a hashed subject.
	 *
	 * @param string $subject Prefixed email or IP.
	 */
	private function key( string $subject ): string {
		return self::KEY_PREFIX . substr( hash_hmac( 'sha256', $subject, wp_salt( 'nonce' ) ), 0, 20 );
	}

	/**
	 * A counter entry [ count, first_seen ], or null.
	 *
	 * @param string $key Transient key.
	 * @return int[]|null
	 */
	private function entry( string $key ): ?array {
		$value = get_transient( $key );
		if ( ! is_array( $value ) || 2 !== count( $value ) ) {
			return null;
		}
		return array( (int) $value[0], (int) $value[1] );
	}

	/**
	 * Add one to a refusal counter.
	 *
	 * @param string $reason Reason.
	 */
	private function count( string $reason ): void {
		$counts            = $this->counts();
		$counts[ $reason ] = $counts[ $reason ] + 1;
		Lifecycle::set_state( 'spam_counts', $counts );
	}
}
