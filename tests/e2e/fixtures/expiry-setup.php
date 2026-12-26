<?php
/**
 * Test-only: a Sent quote converted to a pending order, the classic checkout and the Check payments gateway,
 * for expiry.spec. `wp eval-file <this file>`; prints order, quote, pay_url, product and stock_before as JSON.
 *
 * @package Performant\RequestAQuote
 */

use Performant\RequestAQuote\Order\Converter;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;

require_once dirname( __DIR__, 2 ) . '/fixtures/StoreFixture.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/QuoteFixture.php';

$perfquote_ids = StoreFixture::seed();
StoreFixture::reset_stock();
wc_update_product_stock( $perfquote_ids['variations']['M'], 100 );
StoreFixture::tax( true );
update_option( 'woocommerce_coming_soon', 'no' );

// The classic checkout, so the order-pay page is WooCommerce's shortcode form.
wp_update_post(
	array(
		'ID'           => (int) get_option( 'woocommerce_checkout_page_id' ),
		'post_content' => '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->',
	)
);
$perfquote_cheque            = (array) get_option( 'woocommerce_cheque_settings', array() );
$perfquote_cheque['enabled'] = 'yes';
update_option( 'woocommerce_cheque_settings', $perfquote_cheque );

$perfquote_repo  = new Repository();
$perfquote_quote = QuoteFixture::create( 1 );
foreach ( $perfquote_repo->lines( $perfquote_quote ) as $perfquote_line ) {
	$perfquote_repo->update_lines( $perfquote_quote, array( $perfquote_line['id'] => array( 'unit_price' => '12.50' ) ) );
}
$perfquote_repo->update(
	$perfquote_quote,
	array(
		'status'      => 'sent',
		'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
	)
);
$perfquote_address = StoreFixture::address( 'us' );
$perfquote_order   = ( new Converter( $perfquote_repo ) )->convert( $perfquote_quote, $perfquote_address, $perfquote_address );
if ( ! $perfquote_order instanceof WC_Order ) {
	WP_CLI::error( is_wp_error( $perfquote_order ) ? $perfquote_order->get_error_message() : 'No order.' );
}
$perfquote_lines   = $perfquote_repo->lines( $perfquote_quote );
$perfquote_product = (int) ( $perfquote_lines[0]['variation_id'] ? $perfquote_lines[0]['variation_id'] : $perfquote_lines[0]['product_id'] );

echo wp_json_encode(
	array(
		'order'        => $perfquote_order->get_id(),
		'quote'        => $perfquote_quote,
		'pay_url'      => $perfquote_order->get_checkout_payment_url(),
		'product'      => $perfquote_product,
		'stock_before' => wc_get_product( $perfquote_product )->get_stock_quantity(),
	)
);
