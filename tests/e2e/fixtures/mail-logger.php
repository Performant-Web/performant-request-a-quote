<?php
/**
 * Test-only mail logger (QUALITY §3 `no-email.spec`, SPEC §7 Must never 10). tests/ never ships (.distignore).
 *
 * tests/e2e/org/no-email.spec.ts copies this file into the tests site's wp-content/mu-plugins and
 * removes it, and its log, afterwards. On `pre_wp_mail` it short-circuits every wp_mail() call, so
 * nothing is sent, and notes the subject, the recipients, whether the message holds an accept link
 * (the `perfquote` query argument) and every PHP file on the call stack (relative to wp-content).
 * One JSON object per line in wp-content/perfquote-mail.jsonl.
 *
 * @package Performant\RequestAQuote
 */

add_filter(
	'pre_wp_mail',
	static function ( $short_circuit, $atts ) {
		$to       = $atts['to'] ?? array();
		$to       = is_array( $to ) ? $to : explode( ',', (string) $to );
		$message  = (string) ( $atts['message'] ?? '' );
		$callers  = array();
		$content  = wp_normalize_path( WP_CONTENT_DIR ) . '/';
		$includes = wp_normalize_path( ABSPATH );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- naming the caller is this logger's job.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = wp_normalize_path( (string) ( $frame['file'] ?? '' ) );
			if ( '' === $file || __FILE__ === $frame['file'] ) {
				continue;
			}
			$callers[] = str_starts_with( $file, $content ) ? substr( $file, strlen( $content ) ) : str_replace( $includes, '', $file );
		}
		$line = array(
			'subject'     => (string) ( $atts['subject'] ?? '' ),
			'to'          => array_values( array_filter( array_map( 'trim', $to ) ) ),
			'accept_link' => (bool) preg_match( '/[?&](amp;|#038;)?perfquote=/', $message ),
			'callers'     => array_values( array_unique( $callers ) ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only log.
		file_put_contents( WP_CONTENT_DIR . '/perfquote-mail.jsonl', wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX );
		return true;
	},
	PHP_INT_MAX,
	2
);
