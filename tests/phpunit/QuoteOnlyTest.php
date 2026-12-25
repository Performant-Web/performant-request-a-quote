<?php
/**
 * Catalog\QuoteOnly: the flag, the hidden price and add to cart, the blocked purchase (F1, SPEC §6.9).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Catalog\QuoteOnly;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WC_Cart_Session;
use WC_Product_Simple;
use WC_Structured_Data;
use WP_Block;
use WP_REST_Request;
use WP_UnitTestCase;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own REST global.

/**
 * Covers QuoteOnly on the quote lab's store.
 */
class QuoteOnlyTest extends WP_UnitTestCase {

	/**
	 * Store fixture ids.
	 *
	 * @var array<string,mixed>
	 */
	private $ids;

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		$this->ids = StoreFixture::seed();
		StoreFixture::tax( false );
		QuoteOnly::flush();
		wc_load_cart();
		WC()->cart->empty_cart();
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
		QuoteOnly::unregister();
		QuoteOnly::register();
		QuoteOnly::flush();
		parent::tear_down();
	}

	private function flag_product( int $id ): void {
		$product = wc_get_product( $id );
		$product->update_meta_data( QuoteOnly::META_KEY, 'yes' );
		$product->save();
	}

	private function product_in_category( int $term_id ): \WC_Product {
		$product = new WC_Product_Simple();
		$product->set_name( 'In category' );
		$product->set_regular_price( '12.00' );
		$product->set_category_ids( array( $term_id ) );
		$product->save();
		return wc_get_product( $product->get_id() );
	}

	public function test_flagged_simple_product_has_no_price_and_cannot_be_bought() {
		$this->flag_product( $this->ids['simple'] );
		$product = wc_get_product( $this->ids['simple'] );

		$this->assertTrue( QuoteOnly::is_quote_only( $product ) );
		$this->assertFalse( $product->is_purchasable() );
		$this->assertSame( '', $product->get_price_html() );
		$this->assertFalse( @WC()->cart->add_to_cart( $this->ids['simple'] ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- wc_add_notice output.
		$this->assertTrue( WC()->cart->is_empty() );
	}

	public function test_flagged_product_structured_data_has_no_offers() {
		$this->flag_product( $this->ids['simple'] );
		$data = new WC_Structured_Data();
		$data->generate_product_data( wc_get_product( $this->ids['simple'] ) );
		$markup = $data->get_data();
		$this->assertNotEmpty( $markup );
		foreach ( $markup as $item ) {
			$this->assertArrayNotHasKey( 'offers', $item );
		}
	}

	public function test_unflagged_product_structured_data_keeps_offers() {
		$data = new WC_Structured_Data();
		$data->generate_product_data( wc_get_product( $this->ids['simple'] ) );
		$this->assertArrayHasKey( 'offers', $data->get_data()[0] );
	}

	public function test_category_and_child_category_flag_cover_their_products() {
		$parent = wp_insert_term( 'Quote parent', 'product_cat' );
		$child  = wp_insert_term( 'Quote child', 'product_cat', array( 'parent' => $parent['term_id'] ) );
		$other  = wp_insert_term( 'Not quote', 'product_cat' );
		update_term_meta( $parent['term_id'], QuoteOnly::META_KEY, 'yes' );

		$this->assertTrue( QuoteOnly::is_quote_only( $this->product_in_category( $parent['term_id'] ) ) );
		$this->assertTrue( QuoteOnly::is_quote_only( $this->product_in_category( $child['term_id'] ) ) );
		$this->assertFalse( QuoteOnly::is_quote_only( $this->product_in_category( $other['term_id'] ) ) );
	}

	public function test_variation_of_flagged_variable_product_is_hidden_and_unpurchasable() {
		$this->flag_product( $this->ids['variable'] );
		$variable  = wc_get_product( $this->ids['variable'] );
		$variation = wc_get_product( $this->ids['variations']['S'] );

		$this->assertTrue( QuoteOnly::is_quote_only( $variation ) );
		$this->assertFalse( $variation->is_purchasable() );
		$this->assertSame( '', $variable->get_price_html() );
		$data = $variable->get_available_variation( $variation );
		$this->assertSame( '', $data['price_html'] );
	}

	public function test_variation_of_unflagged_variable_product_keeps_its_price() {
		$variable  = wc_get_product( $this->ids['variable'] );
		$variation = wc_get_product( $this->ids['variations']['S'] );
		$this->assertTrue( $variation->is_purchasable() );
		$this->assertNotSame( '', $variable->get_available_variation( $variation )['price_html'] );
	}

	public function test_store_api_add_item_refuses_flagged_product() {
		global $wp_rest_server;
		$this->flag_product( $this->ids['simple'] );
		$wp_rest_server = null;

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_param( 'id', $this->ids['simple'] );
		$request->set_param( 'quantity', 1 );
		$response = rest_do_request( $request );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertTrue( WC()->cart->is_empty() );
	}

	public function test_store_api_add_item_accepts_unflagged_product() {
		global $wp_rest_server;
		$wp_rest_server = null;

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_param( 'id', $this->ids['simple'] );
		$request->set_param( 'quantity', 1 );
		$response = rest_do_request( $request );

		$this->assertLessThan( 300, $response->get_status() );
	}

	public function test_product_price_block_prints_no_price_for_flagged_product() {
		$block = array(
			'blockName'    => 'woocommerce/product-price',
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);

		$before = ( new WP_Block( $block, array( 'postId' => $this->ids['simple'] ) ) )->render();
		$this->assertStringContainsString( '15.00', $before );

		$this->flag_product( $this->ids['simple'] );
		$after = ( new WP_Block( $block, array( 'postId' => $this->ids['simple'] ) ) )->render();
		$this->assertStringNotContainsString( '15.00', $after );
		$this->assertStringNotContainsString( '20.00', $after );
		$this->assertStringNotContainsString( 'woocommerce-Price-amount', $after );
	}

	public function test_unflagged_product_is_identical_with_and_without_our_filters() {
		$with = $this->price_purchasable_and_total( $this->ids['simple'] );
		QuoteOnly::unregister();
		$without = $this->price_purchasable_and_total( $this->ids['simple'] );

		$this->assertSame( $without, $with );
		$this->assertTrue( $with['purchasable'] );
		$this->assertNotSame( '', $with['price_html'] );
		// The product's sale price is in the total (shipping and tax depend on the runner's customer location).
		$this->assertGreaterThanOrEqual( 15.0, (float) $with['total'] );
	}

	/**
	 * What a shopper sees and pays for one of the product.
	 *
	 * @param int $id Product id.
	 * @return array{price_html:string,purchasable:bool,total:string}
	 */
	private function price_purchasable_and_total( int $id ): array {
		$product = wc_get_product( $id );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $id );
		WC()->cart->calculate_totals();
		$result = array(
			'price_html'  => $product->get_price_html(),
			'purchasable' => $product->is_purchasable(),
			'total'       => wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ),
		);
		WC()->cart->empty_cart();
		return $result;
	}

	public function test_filter_turns_the_flag_on_and_off() {
		$product = wc_get_product( $this->ids['simple'] );
		add_filter( 'perfquote_quote_only', '__return_true' );
		$this->assertTrue( QuoteOnly::is_quote_only( $product ) );
		remove_filter( 'perfquote_quote_only', '__return_true' );

		$this->flag_product( $this->ids['simple'] );
		$product = wc_get_product( $this->ids['simple'] );
		add_filter( 'perfquote_quote_only', '__return_false' );
		$this->assertFalse( QuoteOnly::is_quote_only( $product ) );
		$this->assertTrue( $product->is_purchasable() );
		remove_filter( 'perfquote_quote_only', '__return_false' );
	}

	public function test_subscription_product_is_never_quote_only() {
		$subscription = new class() extends WC_Product_Simple {
			public function get_type() {
				return 'subscription';
			}
		};
		$subscription->update_meta_data( QuoteOnly::META_KEY, 'yes' );
		add_filter( 'perfquote_quote_only', '__return_true' );
		$this->assertFalse( QuoteOnly::is_quote_only( $subscription ) );
		remove_filter( 'perfquote_quote_only', '__return_true' );
	}

	public function test_flagged_product_in_cart_is_removed_when_cart_loads_from_session() {
		WC()->cart->add_to_cart( $this->ids['simple'] );
		WC()->session->set( 'cart', WC()->cart->get_cart_for_session() );
		WC()->cart->set_cart_contents( array() );

		$this->flag_product( $this->ids['simple'] );
		@( new WC_Cart_Session( WC()->cart ) )->get_cart_from_session(); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- wc_add_notice output.

		$this->assertTrue( WC()->cart->is_empty() );
	}

	public function test_unflagged_product_in_cart_survives_loading_from_session() {
		WC()->cart->add_to_cart( $this->ids['simple'] );
		WC()->session->set( 'cart', WC()->cart->get_cart_for_session() );
		WC()->cart->set_cart_contents( array() );

		( new WC_Cart_Session( WC()->cart ) )->get_cart_from_session();

		$this->assertSame( 1, WC()->cart->get_cart_contents_count() );
	}
}
