<?php
/**
 * Settings: one option, perfquote_settings, with the F9 defaults and sanitising save (SPEC §9, F9).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote;

use WP_Error;
use WP_Post;

/**
 * Reads and writes the Settings tab's values. Every value read goes through the same check as a save, so a
 * corrupted option gives the defaults for the bad keys rather than a fatal (P3).
 */
final class Settings {

	/**
	 * The one option that holds every setting.
	 */
	const KEY = 'perfquote_settings';

	/**
	 * Autoload on: small values, read on every product and shop page to decide on the button. Autoloaded, they
	 * come with the one query WordPress already makes, so those pages stay at +0 queries (SPEC §9, §10).
	 */
	const AUTOLOAD = true;

	/**
	 * Defaults for each key; a store with no change works (F9, design-guidance 13).
	 */
	const DEFAULTS = array(
		'button'           => 'quote_only',
		'quote_page'       => 0,
		'expiry_days'      => 14,
		'retention_months' => 24,
		'reminder_days'    => 3,
		'shop_email'       => '',
		'keep_data'        => false,
	);

	/**
	 * Stored values for this request, or null when not read yet.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $memo = null;

	/**
	 * Every setting: stored values that pass the check, the defaults for the rest.
	 *
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		$stored = get_option( self::KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$all = array();
		foreach ( self::DEFAULTS as $key => $default ) {
			$clean       = isset( $stored[ $key ] ) ? self::clean( $key, $stored[ $key ] ) : null;
			$all[ $key ] = $clean ?? $default;
		}

		self::$memo = $all;
		return $all;
	}

	/**
	 * One setting by key; null for a key that does not exist.
	 *
	 * @param string $key A key of DEFAULTS.
	 * @return mixed
	 */
	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Save the keys given; keys not given keep their value. Writes nothing if any given value is refused.
	 *
	 * @param array<string,mixed> $input Values from the Settings tab (already nonce- and capability-checked).
	 * @return array<string,mixed>|WP_Error The stored settings, or the first refused value.
	 */
	public static function save( array $input ) {
		$next = self::all();
		foreach ( self::DEFAULTS as $key => $default ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$clean = self::clean( $key, $input[ $key ] );
			if ( null === $clean ) {
				return new WP_Error(
					'perfquote_invalid_setting',
					/* translators: %s: the setting's name, as it appears on the Settings tab. */
					sprintf( __( 'Check the value of %s.', 'performant-request-a-quote' ), $key ),
					array(
						'field'  => $key,
						'status' => 400,
					)
				);
			}
			$next[ $key ] = $clean;
		}

		update_option( self::KEY, $next, self::AUTOLOAD );
		self::flush();

		return self::all();
	}

	/**
	 * Days a new quote stays open: the setting, through perfquote_default_expiry_days, at least 1 and at most 365.
	 */
	public static function expiry_days(): int {
		$days = apply_filters( 'perfquote_default_expiry_days', self::get( 'expiry_days' ) );
		return self::clamp( $days, 1, 365 );
	}

	/**
	 * Months a quote is kept before retention removes it: the setting, through perfquote_retention_months,
	 * at least 1 and at most 120.
	 */
	public static function retention_months(): int {
		$months = apply_filters( 'perfquote_retention_months', self::get( 'retention_months' ) );
		return self::clamp( $months, 1, 120 );
	}

	/**
	 * Days before expiry that a reminder goes out: the setting, through perfquote_reminder_days, at least 0 and at
	 * most 30. 0 means no reminders; the filter is clamped the same way as the setting.
	 */
	public static function reminder_days(): int {
		$days = apply_filters( 'perfquote_reminder_days', self::get( 'reminder_days' ) );
		return self::clamp( $days, 0, 30 );
	}

	/**
	 * The address quotes are sent from and the store's copies go to: the override, or the site's admin email.
	 */
	public static function shop_email(): string {
		$email = (string) self::get( 'shop_email' );
		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}

	/**
	 * The permalink of the chosen quote page, or '' when none is chosen or the page is not published.
	 */
	public static function quote_page_url(): string {
		$id = (int) self::get( 'quote_page' );
		if ( $id <= 0 ) {
			return '';
		}

		$page = get_post( $id );
		if ( ! $page instanceof WP_Post || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
			return '';
		}
		return (string) get_permalink( $page );
	}

	/**
	 * Forget the values read for this request, so the next read sees the stored option again.
	 */
	public static function flush(): void {
		self::$memo = null;
	}

	/**
	 * The value in its stored form, or null when it is refused.
	 *
	 * @param string $key   A key of DEFAULTS.
	 * @param mixed  $value The value to check.
	 * @return mixed
	 */
	private static function clean( string $key, $value ) {
		switch ( $key ) {
			case 'button':
				return in_array( $value, array( 'quote_only', 'all' ), true ) ? $value : null;
			case 'quote_page':
				return self::int_between( $value, 0, PHP_INT_MAX );
			case 'expiry_days':
				return self::int_between( $value, 1, 365 );
			case 'retention_months':
				return self::int_between( $value, 1, 120 );
			case 'reminder_days':
				return self::int_between( $value, 0, 30 );
			case 'shop_email':
				return self::email( $value );
			case 'keep_data':
				return filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		}
		return null;
	}

	/**
	 * An integer in range, or null.
	 *
	 * @param mixed $value The value to check.
	 * @param int   $min   Lowest allowed value.
	 * @param int   $max   Highest allowed value.
	 */
	private static function int_between( $value, int $min, int $max ): ?int {
		$int = filter_var(
			$value,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => $min,
					'max_range' => $max,
				),
			)
		);
		return false === $int ? null : $int;
	}

	/**
	 * An email address, '' for none, or null when the value is not an address.
	 *
	 * @param mixed $value The value to check.
	 */
	private static function email( $value ): ?string {
		if ( '' === $value ) {
			return '';
		}
		if ( ! is_string( $value ) || false === is_email( $value ) ) {
			return null;
		}
		return sanitize_email( $value );
	}

	/**
	 * Clamp a filtered number into a range.
	 *
	 * @param mixed $value The value a filter returned.
	 * @param int   $min   Lowest allowed value.
	 * @param int   $max   Highest allowed value.
	 */
	private static function clamp( $value, int $min, int $max ): int {
		return max( $min, min( $max, (int) $value ) );
	}
}
