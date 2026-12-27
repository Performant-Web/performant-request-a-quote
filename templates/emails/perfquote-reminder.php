<?php
/**
 * "Quote expiry reminder" email, HTML (to the shopper).
 *
 * Override it by copying it to yourtheme/woocommerce/emails/perfquote-reminder.php.
 * It never gets the quote's accept link or token: only, for an accepted quote, the order's pay link.
 *
 * @package Performant\RequestAQuote
 *
 * @var string   $quote_number
 * @var string   $expires      Expiry date in the store's time zone.
 * @var string   $pay_url      The order's pay link for an accepted quote, else ''.
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template scope, and WooCommerce's own email hooks.

do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<?php if ( '' === $pay_url ) : ?>
	<p>
		<?php
		/* translators: 1: quote number, 2: store name, 3: expiry date. */
		printf( esc_html__( 'Your quote #%1$s from %2$s expires on %3$s.', 'performant-request-a-quote' ), esc_html( $quote_number ), esc_html( $email->get_blogname() ), esc_html( $expires ) );
		?>
	</p>
	<p><?php esc_html_e( 'To accept it, use the link in the quote email we sent you.', 'performant-request-a-quote' ); ?></p>
<?php else : ?>
	<p>
		<?php
		/* translators: 1: quote number, 2: expiry date. */
		printf( esc_html__( 'Your order for quote #%1$s is waiting for payment and expires on %2$s.', 'performant-request-a-quote' ), esc_html( $quote_number ), esc_html( $expires ) );
		?>
	</p>
	<p><a class="button" href="<?php echo esc_url( $pay_url ); ?>"><?php esc_html_e( 'Pay for your order', 'performant-request-a-quote' ); ?></a></p>
<?php endif; ?>
<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
