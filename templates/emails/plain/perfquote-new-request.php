<?php
/**
 * "New quote request" email, plain text (to the store).
 *
 * Override it by copying it to yourtheme/woocommerce/emails/plain/perfquote-new-request.php.
 *
 * @package Performant\RequestAQuote
 *
 * @var array<string,mixed>            $quote
 * @var array<int,array<string,mixed>> $lines
 * @var string                         $admin_url
 * @var string                         $email_heading
 * @var string                         $additional_content
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template scope, and WooCommerce's own email hooks.

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";

/* translators: %s: quote number. */
printf( esc_html__( 'Quote number: #%s', 'performant-request-a-quote' ) . "\n", esc_html( (string) $quote['id'] ) );
/* translators: %s: date the request was made. */
printf( esc_html__( 'Date: %s', 'performant-request-a-quote' ) . "\n", esc_html( (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $quote['created_gmt'] . ' UTC' ) ) ) );
/* translators: %s: shopper's name. */
printf( esc_html__( 'Name: %s', 'performant-request-a-quote' ) . "\n", esc_html( (string) $quote['name'] ) );
/* translators: %s: shopper's email address. */
printf( esc_html__( 'Email: %s', 'performant-request-a-quote' ) . "\n\n", esc_html( (string) $quote['email'] ) );

if ( '' !== (string) $quote['note'] ) {
	echo esc_html__( 'Note:', 'performant-request-a-quote' ) . "\n" . esc_html( (string) $quote['note'] ) . "\n\n";
}

foreach ( $lines as $line ) {
	echo esc_html( (string) $line['name'] ) . ' × ' . esc_html( (string) $line['quantity'] ) . "\n";
}

echo "\n" . esc_html__( 'Open the quote:', 'performant-request-a-quote' ) . ' ' . esc_url_raw( $admin_url ) . "\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}

echo esc_html( wp_strip_all_tags( (string) apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ) );
