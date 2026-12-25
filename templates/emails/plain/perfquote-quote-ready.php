<?php
/**
 * "Your quote" email, plain text (to the shopper).
 *
 * Override it by copying it to yourtheme/woocommerce/emails/plain/perfquote-quote-ready.php.
 *
 * @package Performant\RequestAQuote
 *
 * @var array<int,array<string,mixed>> $lines      Name, quantity, and unit price and total as text.
 * @var string                         $shipping
 * @var string                         $store_note
 * @var string                         $expires
 * @var string                         $accept_url
 * @var string                         $email_heading
 * @var string                         $additional_content
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template scope, and WooCommerce's own email hooks.

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";

foreach ( $lines as $line ) {
	echo esc_html( $line['name'] ) . ' × ' . esc_html( (string) $line['quantity'] );
	if ( '' !== $line['unit_price'] ) {
		echo ' @ ' . esc_html( $line['unit_price'] ) . ' = ' . esc_html( $line['total'] );
	}
	echo "\n";
}

if ( '' !== $shipping ) {
	echo esc_html__( 'Shipping:', 'performant-request-a-quote' ) . ' ' . esc_html( $shipping ) . "\n";
}
echo "\n";

if ( '' !== $store_note ) {
	echo esc_html( $store_note ) . "\n\n";
}

if ( '' !== $expires ) {
	/* translators: %s: expiry date. */
	printf( esc_html__( 'This quote is valid until %s.', 'performant-request-a-quote' ) . "\n\n", esc_html( $expires ) );
}

echo esc_html__( 'View and accept your quote:', 'performant-request-a-quote' ) . ' ' . esc_url_raw( $accept_url ) . "\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}

echo esc_html( wp_strip_all_tags( (string) apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ) );
