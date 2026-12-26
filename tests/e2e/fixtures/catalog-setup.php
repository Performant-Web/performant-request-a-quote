<?php
/**
 * Test-only: the quote lab's store with the simple and variable products quote-only and a quote page chosen,
 * for catalog.spec, form.spec and assets.spec. `wp eval-file <this file>`; prints the product and page URLs and IDs as JSON.
 *
 * @package Performant\RequestAQuote
 */

use Performant\RequestAQuote\Catalog\QuoteOnly;
use Performant\RequestAQuote\Settings;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;

require_once dirname( __DIR__, 2 ) . '/fixtures/StoreFixture.php';

$perfquote_ids = StoreFixture::seed();
// A new store is in coming-soon mode, which shows guests a placeholder instead of the products.
update_option( 'woocommerce_coming_soon', 'no' );
foreach ( array( $perfquote_ids['simple'], $perfquote_ids['variable'] ) as $perfquote_id ) {
	$perfquote_product = wc_get_product( $perfquote_id );
	$perfquote_product->update_meta_data( QuoteOnly::META_KEY, 'yes' );
	$perfquote_product->save();
}

$perfquote_page = get_page_by_path( 'perfquote-e2e-quote' );
$perfquote_page = $perfquote_page ? $perfquote_page->ID : wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_title'  => 'Quote',
		'post_name'   => 'perfquote-e2e-quote',
	)
);
// The quote page block, for form.spec.
wp_update_post(
	array(
		'ID'           => $perfquote_page,
		'post_content' => '<!-- wp:performant-request-a-quote/quote-page /-->',
	)
);
Settings::save(
	array(
		'quote_page' => $perfquote_page,
		'button'     => 'quote_only',
	)
);

echo wp_json_encode(
	array(
		'simple'     => get_permalink( $perfquote_ids['simple'] ),
		'variable'   => get_permalink( $perfquote_ids['variable'] ),
		'variation'  => $perfquote_ids['variations']['S'],
		'quote'      => get_permalink( $perfquote_page ),
		'simple_id'  => $perfquote_ids['simple'],
		'variable_id' => $perfquote_ids['variable'],
	)
);
