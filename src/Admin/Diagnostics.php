<?php
/**
 * Copy diagnostics: a plain-text block for a support request (SPEC §9, CORE C8).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Admin;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Request\SpamGuard;
use Performant\RequestAQuote\Settings;

/**
 * Builds the block and prints it on the Settings tab; Site Health → Info shows the same fields. Nothing personal and
 * nothing sent anywhere: no emails, names, notes, tokens, IPs or full URLs.
 */
class Diagnostics {

	/**
	 * Hook the Site Health section.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'debug_information' ) );
	}

	/**
	 * Add our section to Site Health → Info.
	 *
	 * @param array<string,mixed> $info Sections.
	 * @return array<string,mixed>
	 */
	public static function debug_information( array $info ): array {
		$info['performant-request-a-quote'] = array(
			'label'  => __( 'Performant Request a Quote', 'performant-request-a-quote' ),
			'fields' => self::fields(),
		);
		return $info;
	}

	/**
	 * The facts, as Site Health fields: key => { label, value }.
	 *
	 * @return array<string,array{label:string,value:string}>
	 */
	public static function fields(): array {
		global $wpdb;
		$settings = Settings::all();
		$page     = (int) $settings['quote_page'];
		$next     = wp_next_scheduled( Lifecycle::EVENT );
		$values   = array(
			'WordPress'            => get_bloginfo( 'version' ),
			'PHP'                  => PHP_VERSION,
			'Database'             => (string) $wpdb->db_server_info(),
			'Web server'           => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized here.
			'WooCommerce'          => defined( 'WC_VERSION' ) ? WC_VERSION : 'not active',
			'HPOS'                 => self::hpos() ? 'on' : 'off',
			'Checkout'             => self::checkout_kind(),
			'Plugin version'       => PERFQUOTE_VERSION,
			'perfquote_db_version' => (string) get_option( 'perfquote_db_version', 0 ),
			'button'               => (string) $settings['button'],
			'quote_page'           => $page > 0 ? $page . ( 'publish' === get_post_status( $page ) ? ' (published)' : ' (not published)' ) : 'none',
			'expiry_days'          => (string) $settings['expiry_days'],
			'retention_months'     => (string) $settings['retention_months'],
			'reminder_days'        => (string) $settings['reminder_days'],
			'keep_data'            => $settings['keep_data'] ? 'yes' : 'no',
			'shop_email'           => '' === (string) $settings['shop_email'] ? 'default' : 'set',
			'Next daily run'       => $next ? gmdate( 'Y-m-d H:i', $next ) . ' UTC' : 'not scheduled',
			'Quotes by status'     => self::counts(),
			'Spam refusals'        => self::spam(),
			'Multisite'            => is_multisite() ? 'yes' : 'no',
			'Theme'                => self::theme(),
			'Active plugins'       => self::plugins(),
			'Home URL'             => (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'Problems'             => self::problems(),
		);
		$fields   = array();
		foreach ( $values as $label => $value ) {
			$fields[ sanitize_key( str_replace( ' ', '_', $label ) ) ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		return $fields;
	}

	/**
	 * The block: one "label: value" per line.
	 */
	public static function text(): string {
		$lines = array();
		foreach ( self::fields() as $field ) {
			$lines[] = $field['label'] . ': ' . $field['value'];
		}
		return implode( "\n", $lines );
	}

	/**
	 * Print the heading, the read-only block and the copy button; the script is inline here only.
	 */
	public static function render(): void {
		echo '<div class="perfquote-diagnostics"><h2>' . esc_html__( 'Copy diagnostics', 'performant-request-a-quote' ) . '</h2>';
		echo '<p>' . esc_html__( 'Paste this into your support request.', 'performant-request-a-quote' ) . '</p>';
		echo '<p><label class="screen-reader-text" for="perfquote-diagnostics-text">' . esc_html__( 'Diagnostics', 'performant-request-a-quote' ) . '</label>';
		echo '<textarea id="perfquote-diagnostics-text" class="large-text code" rows="14" readonly onfocus="this.select()">' . esc_textarea( self::text() ) . '</textarea></p>';
		echo '<p><button type="button" class="button" id="perfquote-diagnostics-copy" hidden>' . esc_html__( 'Copy diagnostics', 'performant-request-a-quote' ) . '</button> ';
		echo '<span id="perfquote-diagnostics-status" role="status" aria-live="polite"></span></p></div>';
		$done = wp_json_encode( __( 'Copied.', 'performant-request-a-quote' ) );
		echo '<script>( function () { var b = document.getElementById( "perfquote-diagnostics-copy" ), t = document.getElementById( "perfquote-diagnostics-text" ), s = document.getElementById( "perfquote-diagnostics-status" );'
			. ' if ( ! b || ! navigator.clipboard ) { return; } b.hidden = false;'
			. ' b.addEventListener( "click", function () { navigator.clipboard.writeText( t.value ).then( function () { s.textContent = ' . $done . '; } ); } ); }() );</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-encoded string.
	}

	/**
	 * Whether WooCommerce stores orders in its own tables.
	 */
	private static function hpos(): bool {
		return class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Block or classic checkout page.
	 */
	private static function checkout_kind(): string {
		$id = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0;
		if ( $id <= 0 ) {
			return 'no checkout page';
		}
		return has_block( 'woocommerce/checkout', $id ) ? 'block' : 'classic';
	}

	/**
	 * Quote counts by status, "status n, status n".
	 */
	private static function counts(): string {
		if ( ! Lifecycle::ready() ) {
			return 'tables not ready';
		}
		return self::pairs( ( new Repository() )->counts_by_status() );
	}

	/**
	 * Spam refusal counters.
	 */
	private static function spam(): string {
		return self::pairs( ( new SpamGuard() )->counts() );
	}

	/**
	 * "key n, key n".
	 *
	 * @param array<string,int> $map Counts.
	 */
	private static function pairs( array $map ): string {
		$out = array();
		foreach ( $map as $key => $n ) {
			$out[] = $key . ' ' . $n;
		}
		return implode( ', ', $out );
	}

	/**
	 * The active theme, name and version.
	 */
	private static function theme(): string {
		$theme = wp_get_theme();
		return $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' );
	}

	/**
	 * Active plugins, name and version, on this site and (multisite) the network.
	 */
	private static function plugins(): string {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out = array();
		foreach ( array_unique( $active ) as $file ) {
			$path = WP_PLUGIN_DIR . '/' . $file;
			if ( is_readable( $path ) ) {
				$data  = get_plugin_data( $path, false, false );
				$out[] = ( '' !== $data['Name'] ? $data['Name'] : $file ) . ' ' . $data['Version'];
			}
		}
		return implode( '; ', $out );
	}

	/**
	 * The detected problems' causes, or "none".
	 */
	private static function problems(): string {
		$causes = array_column( Problems::detected(), 'cause' );
		return $causes ? implode( ' ', $causes ) : 'none';
	}
}
