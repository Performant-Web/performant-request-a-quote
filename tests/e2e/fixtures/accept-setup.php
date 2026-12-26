<?php
/**
 * Test-only: a Sent quote of the quote lab's three products with its accept link, the classic or the block cart and
 * checkout, HPOS on and the Check payments gateway, for quote-to-paid.spec. `wp eval-file <this file> [mode]`:
 * `classic` (the default) or `block` prints the link and totals as JSON; `restore` only puts the classic pages back.
 *
 * @package Performant\RequestAQuote
 */

use Performant\RequestAQuote\Accept\AcceptPage;
use Performant\RequestAQuote\Catalog\QuoteOnly;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\TokenService;
use Performant\RequestAQuote\Settings;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;

require_once dirname( __DIR__, 2 ) . '/fixtures/StoreFixture.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/QuoteFixture.php';

$perfquote_mode = isset( $args[0] ) ? (string) $args[0] : 'classic';

/**
 * WooCommerce's own default content for its cart or checkout page, with every inner block, as a new store gets it.
 *
 * @param string $which 'cart' or 'checkout'.
 */
function perfquote_e2e_block_page( string $which ): string {
	$method = 'get_' . $which . '_block_content';
	if ( ! method_exists( 'WC_Install', $method ) ) {
		return '<!-- wp:woocommerce/' . $which . ' /-->';
	}
	$reflection = new ReflectionMethod( 'WC_Install', $method );
	$reflection->setAccessible( true );
	return (string) $reflection->invoke( null );
}

/**
 * Sets one of WooCommerce's pages' content.
 *
 * @param string $option  The page's option, e.g. woocommerce_checkout_page_id.
 * @param string $content The new content.
 */
function perfquote_e2e_page_content( string $option, string $content ): void {
	wp_update_post(
		array(
			'ID'           => (int) get_option( $option ),
			'post_content' => wp_slash( $content ),
		)
	);
}

// The org suite's specs delete every page (requestUtils.deleteAllPages), WooCommerce's cart and checkout pages included,
// and the order-pay URL is the checkout page's: bring back any that is missing, so this spec doesn't depend on the order.
if ( class_exists( 'WC_Install' ) ) {
	WC_Install::create_pages();
}

// The order-pay page is WooCommerce's own form in both modes (SPEC §11); the checkout block renders it too.
// The block mode keeps the cart page's earlier content, so `restore` can put it back for the other specs.
if ( 'block' === $perfquote_mode ) {
	if ( false === get_option( 'perfquote_e2e_cart_content' ) ) {
		update_option( 'perfquote_e2e_cart_content', get_post_field( 'post_content', (int) get_option( 'woocommerce_cart_page_id' ) ), false );
	}
	perfquote_e2e_page_content( 'woocommerce_cart_page_id', perfquote_e2e_block_page( 'cart' ) );
	perfquote_e2e_page_content( 'woocommerce_checkout_page_id', perfquote_e2e_block_page( 'checkout' ) );
} else {
	perfquote_e2e_page_content( 'woocommerce_checkout_page_id', '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->' );
}
if ( 'restore' === $perfquote_mode ) {
	$perfquote_cart = get_option( 'perfquote_e2e_cart_content' );
	if ( false !== $perfquote_cart ) {
		perfquote_e2e_page_content( 'woocommerce_cart_page_id', (string) $perfquote_cart );
		delete_option( 'perfquote_e2e_cart_content' );
	}
	return;
}

$perfquote_ids = StoreFixture::seed();
StoreFixture::reset_stock();
// catalog-setup.php, run by earlier specs, leaves the simple product quote-only; the block run's normal purchase needs it plain.
$perfquote_simple = wc_get_product( $perfquote_ids['simple'] );
$perfquote_simple->delete_meta_data( QuoteOnly::META_KEY );
$perfquote_simple->save();
wc_update_product_stock( $perfquote_ids['variations']['M'], 100 );
StoreFixture::tax( true );
update_option( 'woocommerce_coming_soon', 'no' );
// SPEC §12: the main flow runs with HPOS on.
update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );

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
		'mode'     => $perfquote_mode,
		'hpos'     => get_option( 'woocommerce_custom_orders_table_enabled' ),
		'simple'   => $perfquote_ids['simple'],
		'price'    => (float) wc_get_product( $perfquote_ids['simple'] )->get_price(),
		'checkout' => wc_get_checkout_url(),
	)
);
