<?php
/**
 * "Your quote" email, HTML (to the shopper).
 *
 * Override it by copying it to yourtheme/woocommerce/emails/perfquote-quote-ready.php.
 *
 * @package Performant\RequestAQuote
 *
 * @var array<int,array<string,mixed>> $lines      Name, quantity, and unit price and total already formatted.
 * @var string                         $shipping   Formatted fixed shipping, or ''.
 * @var string                         $store_note
 * @var string                         $expires    Expiry date in the store's time zone, or ''.
 * @var string                         $accept_url
 * @var string                         $email_heading
 * @var string                         $additional_content
 * @var WC_Email                       $email
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template scope, and WooCommerce's own email hooks.

do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<table class="td" cellspacing="0" cellpadding="6" border="1" style="width: 100%;">
	<thead>
		<tr>
			<th class="td" scope="col"><?php esc_html_e( 'Product', 'performant-request-a-quote' ); ?></th>
			<th class="td" scope="col"><?php esc_html_e( 'Quantity', 'performant-request-a-quote' ); ?></th>
			<th class="td" scope="col"><?php esc_html_e( 'Unit price', 'performant-request-a-quote' ); ?></th>
			<th class="td" scope="col"><?php esc_html_e( 'Total', 'performant-request-a-quote' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $lines as $line ) : ?>
			<tr>
				<td class="td"><?php echo esc_html( $line['name'] ); ?></td>
				<td class="td"><?php echo esc_html( (string) $line['quantity'] ); ?></td>
				<td class="td"><?php echo wp_kses_post( $line['unit_price'] ); ?></td>
				<td class="td"><?php echo wp_kses_post( $line['total'] ); ?></td>
			</tr>
		<?php endforeach; ?>
	</tbody>
	<?php if ( '' !== $shipping ) : ?>
		<tfoot>
			<tr>
				<th class="td" scope="row" colspan="3"><?php esc_html_e( 'Shipping', 'performant-request-a-quote' ); ?></th>
				<td class="td"><?php echo wp_kses_post( $shipping ); ?></td>
			</tr>
		</tfoot>
	<?php endif; ?>
</table>

<?php if ( '' !== $store_note ) : ?>
	<p><?php echo nl2br( esc_html( $store_note ) ); ?></p>
<?php endif; ?>

<?php if ( '' !== $expires ) : ?>
	<p>
		<?php
		/* translators: %s: expiry date. */
		printf( esc_html__( 'This quote is valid until %s.', 'performant-request-a-quote' ), esc_html( $expires ) );
		?>
	</p>
<?php endif; ?>

<p><a class="button" href="<?php echo esc_url( $accept_url ); ?>"><?php esc_html_e( 'View and accept your quote', 'performant-request-a-quote' ); ?></a></p>
<p><?php echo esc_html( $accept_url ); ?></p>
<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
