<?php
/**
 * Test-only fixture for tests/e2e/org/security.spec.ts (the pilot plugins). tests/ never
 * ships (.distignore).
 *
 * The spec copies this file into the tests site's wp-content/mu-plugins and removes it afterwards.
 * It answers one admin-ajax action, `e2e_security_probe`, for any logged-in user, with JSON:
 *
 * - `ajax`: the admin-ajax hooks (`wp_ajax_*`, `wp_ajax_nopriv_*`) named `perfquote_*` or with a
 *   callback in our plugin's folder;
 * - `admin_post`: the same for `admin_post_*` and `admin_post_nopriv_*`;
 * - `rest`: the REST routes under `/performant-quote/` or with a callback in our plugin's folder;
 * - `counts`: row counts of our quotes table and our options (by prefix), not the whole options table;
 * - `nonce`: with `?nonce_for=<action>`, the current user's nonce for that action, so the spec can
 *   send a valid nonce from a user who lacks the capability.
 *
 * admin-ajax.php runs as an admin request, so the plugin's admin hooks are all registered by then.
 *
 * @package Performant\RequestAQuote
 */

/**
 * Whether one hook callback is defined in a file of our plugin.
 *
 * @param mixed $callback A callable as WordPress stores it.
 */
function perfquote_e2e_is_ours( $callback ): bool {
	if ( ! defined( 'PERFQUOTE_FILE' ) ) {
		return false;
	}
	try {
		if ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
			$callback = explode( '::', $callback, 2 );
		}
		if ( is_array( $callback ) && 2 === count( $callback ) ) {
			$reflection = new ReflectionMethod( $callback[0], (string) $callback[1] );
		} elseif ( $callback instanceof Closure || is_string( $callback ) ) {
			$reflection = new ReflectionFunction( $callback );
		} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
			$reflection = new ReflectionMethod( $callback, '__invoke' );
		} else {
			return false;
		}
	} catch ( ReflectionException $e ) {
		return false;
	}
	$file = realpath( (string) $reflection->getFileName() );
	$ours = realpath( dirname( PERFQUOTE_FILE ) );
	return false !== $file && false !== $ours && str_starts_with( $file, $ours . DIRECTORY_SEPARATOR );
}

/**
 * The hooks with one of these prefixes that are ours: by name (`<prefix>perfquote`) or by callback.
 *
 * @param string[] $prefixes Hook name prefixes.
 * @return string[]
 */
function perfquote_e2e_our_hooks( array $prefixes ): array {
	global $wp_filter;
	$found = array();
	foreach ( $wp_filter as $name => $hook ) {
		foreach ( $prefixes as $prefix ) {
			if ( ! str_starts_with( (string) $name, $prefix ) ) {
				continue;
			}
			$ours = str_starts_with( (string) $name, $prefix . 'perfquote' );
			foreach ( $hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$ours = $ours || perfquote_e2e_is_ours( $callback['function'] );
				}
			}
			if ( $ours ) {
				$found[] = (string) $name;
			}
		}
	}
	sort( $found );
	return array_values( array_unique( $found ) );
}

/**
 * The REST routes that are ours: under our namespace, or with a callback in our folder.
 *
 * @return string[]
 */
function perfquote_e2e_our_routes(): array {
	$found = array();
	foreach ( rest_get_server()->get_routes() as $route => $endpoints ) {
		// The bare namespace route is WordPress's own index, with no callback of ours.
		$ours = str_starts_with( $route, '/performant-quote/' ) && '/performant-quote/v1' !== $route;
		foreach ( $endpoints as $endpoint ) {
			foreach ( array( 'callback', 'permission_callback' ) as $key ) {
				$ours = $ours || ( isset( $endpoint[ $key ] ) && perfquote_e2e_is_ours( $endpoint[ $key ] ) );
			}
		}
		if ( $ours ) {
			$found[] = $route;
		}
	}
	sort( $found );
	return $found;
}

/**
 * Row counts of our rows only: our quotes table, and the options whose name has our prefix (SPEC §1), or
 * our transients. WordPress core also writes options (expired transients, cron locks) on its own, so the
 * whole options table would move on a request that wrote nothing of ours.
 *
 * @return array{quotes:int,our_options:int}
 */
function perfquote_e2e_counts(): array {
	global $wpdb;
	$like = static fn ( string $prefix ): string => $wpdb->esc_like( $prefix ) . '%';
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- test-only, read only.
	$quotes  = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'perfquote_quotes' );
	$options = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$like( 'perfquote_' ),
			$like( '_transient_perfquote_' ),
			$like( '_transient_timeout_perfquote_' )
		)
	);
	// phpcs:enable
	return array(
		'quotes'      => (int) $quotes,
		'our_options' => (int) $options,
	);
}

add_action(
	'wp_ajax_e2e_security_probe',
	static function () {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a test-only probe, read only.
		$nonce_for = isset( $_GET['nonce_for'] ) ? sanitize_key( wp_unslash( $_GET['nonce_for'] ) ) : '';
		wp_send_json(
			array(
				'ajax'       => perfquote_e2e_our_hooks( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) ),
				'admin_post' => perfquote_e2e_our_hooks( array( 'admin_post_', 'admin_post_nopriv_' ) ),
				'rest'       => perfquote_e2e_our_routes(),
				'counts'     => perfquote_e2e_counts(),
				'nonce'      => '' === $nonce_for ? '' : wp_create_nonce( $nonce_for ),
			)
		);
	}
);
