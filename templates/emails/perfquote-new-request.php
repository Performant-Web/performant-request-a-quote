<?php
/**
 * "New quote request" email, HTML (to the store).
 *
 * Override it by copying it to yourtheme/woocommerce/emails/perfquote-new-request.php.
 *
 * @package Performant\RequestAQuote
 *
 * @var array<string,mixed>            $quote
 * @var array<int,array<string,mixed>> $lines
 * @var string                         $admin_url
 * @var string                         $email_heading
 * @var string                         $additional_content
 * @var WC_Email                       $email
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template scope, and WooCommerce's own email hooks.

do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<p>
	<?php
	/* translators: %s: quote number. */
	printf( esc_html__( 'Quote number: #%s', 'performant-request-a-quote' ), esc_html( (string) $quote['id'] ) );
	?>
	<br>
	<?php
	/* translators: %s: date the request was made. */
	printf( esc_html__( 'Date: %s', 'performant-request-a-quote' ), esc_html( (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $quote['created_gmt'] . ' UTC' ) ) ) );
	?>
	<br>
	<?php
	/* translators: %s: shopper's name. */
	printf( esc_html__( 'Name: %s', 'performant-request-a-quote' ), esc_html( (string) $quote['name'] ) );
	?>
	<br>
	<?php
	/* translators: %s: shopper's email address. */
	printf( esc_html__( 'Email: %s', 'performant-request-a-quote' ), esc_html( (string) $quote['email'] ) );
	?>
</p>

<?php if ( '' !== (string) $quote['note'] ) : ?>
	<p><strong><?php esc_html_e( 'Note:', 'performant-request-a-quote' ); ?></strong><br><?php echo nl2br( esc_html( (string) $quote['note'] ) ); ?></p>
<?php endif; ?>

<table class="td" cellspacing="0" cellpadding="6" border="1" style="width: 100%;">
	<thead>
		<tr>
			<th class="td" scope="col"><?php esc_html_e( 'Product', 'performant-request-a-quote' ); ?></th>
			<th class="td" scope="col"><?php esc_html_e( 'Quantity', 'performant-request-a-quote' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $lines as $line ) : ?>
			<tr>
				<td class="td"><?php echo esc_html( (string) $line['name'] ); ?></td>
				<td class="td"><?php echo esc_html( (string) $line['quantity'] ); ?></td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>

<p><a href="<?php echo esc_url( $admin_url ); ?>"><?php esc_html_e( 'Open the quote', 'performant-request-a-quote' ); ?></a></p>
<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
