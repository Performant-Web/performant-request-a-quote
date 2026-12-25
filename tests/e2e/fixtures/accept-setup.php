<?php
/**
 * Test-only: a Sent quote of the quote lab's three products with its accept link, the classic checkout and the
 * Check payments gateway, for quote-to-paid.spec. `wp eval-file <this file>`; prints the link and totals as JSON.
 *
 * @package Performant\RequestAQuote
 */

use Performant\RequestAQuote\Accept\AcceptPage;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\TokenService;
use Performant\RequestAQuote\Settings;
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

$perfquote_page = get_page_by_path( 'perfquote-e2e-quote' );
$perfquote_page = $perfquote_page ? $perfquote_page->ID : wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Quote',
		'post_name'    => 'perfquote-e2e-quote',
		'post_content' => '<!-- wp:performant-request-a-quote/quote-page /-->',
	)
);
Settings::save( array( 'quote_page' => $perfquote_page ) );

$perfquote_repo  = new Repository();
$perfquote_quote = QuoteFixture::create( 3 );
$perfquote_total = 0.0;
foreach ( $perfquote_repo->lines( $perfquote_quote ) as $perfquote_line ) {
	$perfquote_repo->update_lines( $perfquote_quote, array( $perfquote_line['id'] => array( 'unit_price' => '12.50' ) ) );
	$perfquote_total += 12.5 * (int) $perfquote_line['quantity'];
}
$perfquote_repo->update(
	$perfquote_quote,
	array(
		'status'      => 'sent',
		'store_note'  => 'Thanks for asking.',
		'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
	)
);
$perfquote_token = ( new TokenService( $perfquote_repo ) )->issue( $perfquote_quote );

echo wp_json_encode(
	array(
		'quote'    => $perfquote_quote,
		'link'     => AcceptPage::url( (string) $perfquote_token ),
		'subtotal' => $perfquote_total,
	)
);
