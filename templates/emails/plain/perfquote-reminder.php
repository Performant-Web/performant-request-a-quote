<?php
/**
 * "Quote expiry reminder" email, plain text (to the shopper).
 *
 * Override it by copying it to yourtheme/woocommerce/emails/plain/perfquote-reminder.php.
 * It never gets the quote's accept link or token: only, for an accepted quote, the order's pay link.
 *
 * @package Performant\RequestAQuote
 *
 * @var string   $quote_number
 * @var string   $expires
 * @var string   $pay_url
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template scope, and WooCommerce's own email hooks.

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";

if ( '' === $pay_url ) {
	/* translators: 1: quote number, 2: store name, 3: expiry date. */
	printf( esc_html__( 'Your quote #%1$s from %2$s expires on %3$s.', 'performant-request-a-quote' ) . "\n\n", esc_html( $quote_number ), esc_html( $email->get_blogname() ), esc_html( $expires ) );
	echo esc_html__( 'To accept it, use the link in the quote email we sent you.', 'performant-request-a-quote' ) . "\n\n";
} else {
	/* translators: 1: quote number, 2: expiry date. */
	printf( esc_html__( 'Your order for quote #%1$s is waiting for payment and expires on %2$s.', 'performant-request-a-quote' ) . "\n\n", esc_html( $quote_number ), esc_html( $expires ) );
	echo esc_html__( 'Pay for your order:', 'performant-request-a-quote' ) . ' ' . esc_url_raw( $pay_url ) . "\n\n";
}

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}

echo esc_html( wp_strip_all_tags( (string) apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ) );
