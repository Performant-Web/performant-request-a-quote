<?php
/**
 * Frontend\ButtonAndList: where the Add to quote button prints, and the assets it brings (F1, Must never 8, 9).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Catalog\QuoteOnly;
use Performant\RequestAQuote\Frontend\ButtonAndList;
use Performant\RequestAQuote\Settings;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WC_Product;
use WC_Product_Simple;
use WP_Block;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- the tests set WooCommerce's $product.

/**
 * Covers ButtonAndList on the quote lab's store.
 */
class ButtonTest extends WP_UnitTestCase {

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
		$page      = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Quote',
			)
		);
		Settings::save(
			array(
				'quote_page' => $page,
				'button'     => 'quote_only',
			)
		);
		QuoteOnly::flush();
		$this->reset_page();
	}

	public function tear_down() {
		ButtonAndList::unregister();
		ButtonAndList::register();
		Settings::flush();
		QuoteOnly::flush();
		parent::tear_down();
	}

	/** A new page view: nothing printed, nothing enqueued. */
	private function reset_page(): void {
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles']  = null;
		ButtonAndList::unregister();
		ButtonAndList::register();
	}

	private function flag_product( int $id ): void {
		$product = wc_get_product( $id );
		$product->update_meta_data( QuoteOnly::META_KEY, 'yes' );
		$product->save();
		QuoteOnly::flush();
	}

	/** Only our callback's output, so WooCommerce's own templates don't get in the way. */
	/**
	 * Prints our single product callback for a product.
	 *
	 * @param WC_Product $item The product.
	 */
	private function ours( WC_Product $item ): string {
		global $product;
		$product = $item;
		ob_start();
		ButtonAndList::print_single();
		return (string) ob_get_clean();
	}

	private function product_button_block( int $id ): string {
		$block = array(
			'blockName'    => 'woocommerce/product-button',
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
		return ( new WP_Block( $block, array( 'postId' => $id ) ) )->render();
	}

	public function test_quote_only_simple_product_prints_one_button_and_enqueues_assets() {
		$this->flag_product( $this->ids['simple'] );
		$html  = $this->ours( wc_get_product( $this->ids['simple'] ) );
		$html .= $this->ours( wc_get_product( $this->ids['simple'] ) );

		$this->assertSame( 1, substr_count( $html, 'class="perfquote-add' ) );
		$this->assertStringContainsString( 'data-product="' . $this->ids['simple'] . '"', $html );
		$this->assertStringContainsString( 'data-quote-url="' . esc_url( Settings::quote_page_url() ) . '"', $html );
		$this->assertTrue( wp_script_is( 'perfquote-quote', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'perfquote-quote', 'enqueued' ) );
	}

	public function test_button_is_hooked_on_the_single_product_summary() {
		$this->flag_product( $this->ids['simple'] );
		$this->assertSame( 31, has_action( 'woocommerce_single_product_summary', array( ButtonAndList::class, 'print_single' ) ) );
		$this->assertSame( 11, has_action( 'woocommerce_after_shop_loop_item', array( ButtonAndList::class, 'print_loop' ) ) );
	}

	public function test_unflagged_product_prints_nothing_in_quote_only_mode() {
		$this->assertSame( '', $this->ours( wc_get_product( $this->ids['simple'] ) ) );
		$this->assertFalse( wp_script_is( 'perfquote-quote', 'enqueued' ) );
		$this->assertFalse( wp_style_is( 'perfquote-quote', 'enqueued' ) );
	}

	public function test_button_on_all_products_prints_for_unflagged_product() {
		Settings::save( array( 'button' => 'all' ) );
		$this->assertStringContainsString( 'perfquote-add', $this->ours( wc_get_product( $this->ids['simple'] ) ) );
	}

	public function test_no_button_without_quote_page() {
		Settings::save( array( 'quote_page' => 0 ) );
		$this->flag_product( $this->ids['simple'] );
		$this->assertSame( '', $this->ours( wc_get_product( $this->ids['simple'] ) ) );
		$this->assertFalse( wp_script_is( 'perfquote-quote', 'enqueued' ) );
	}

	public function test_no_button_for_subscription_product() {
		Settings::save( array( 'button' => 'all' ) );
		$subscription = new class( $this->ids['simple'] ) extends WC_Product_Simple {
			public function get_type() {
				return 'subscription';
			}
		};
		$this->assertSame( '', $this->ours( $subscription ) );
	}

	public function test_product_button_block_appends_button_once_for_quote_only_product() {
		$this->flag_product( $this->ids['simple'] );
		$html = $this->product_button_block( $this->ids['simple'] );
		$this->assertSame( 1, substr_count( $html, 'class="perfquote-add' ) );
	}

	public function test_product_button_block_is_unchanged_for_unflagged_product() {
		$with = $this->product_button_block( $this->ids['simple'] );
		ButtonAndList::unregister();
		$without = $this->product_button_block( $this->ids['simple'] );
		$this->assertSame( $without, $with );
	}

	public function test_filter_changes_the_html() {
		$this->flag_product( $this->ids['simple'] );
		$filter = static function () {
			return '<p>Custom</p>';
		};
		add_filter( 'perfquote_button_html', $filter );
		$html = $this->ours( wc_get_product( $this->ids['simple'] ) );
		remove_filter( 'perfquote_button_html', $filter );
		$this->assertSame( '<p>Custom</p>', $html );
	}

	public function test_html_is_the_same_for_guest_and_customer() {
		$this->flag_product( $this->ids['simple'] );
		wp_set_current_user( 0 );
		$guest = $this->ours( wc_get_product( $this->ids['simple'] ) );
		$this->reset_page();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$customer = $this->ours( wc_get_product( $this->ids['simple'] ) );
		$this->assertNotSame( '', $guest );
		$this->assertSame( $guest, $customer );
	}

	public function test_quote_only_variable_product_gets_selects_and_variation_map() {
		$this->flag_product( $this->ids['variable'] );
		$html = $this->ours( wc_get_product( $this->ids['variable'] ) );
		$this->assertStringContainsString( '<select class="perfquote-attr"', $html );
		$this->assertStringContainsString( (string) $this->ids['variations']['S'], $html );
		$this->assertStringNotContainsString( '30.00', $html );
	}

	public function test_variable_product_in_a_loop_links_to_choose_options() {
		$this->flag_product( $this->ids['variable'] );
		global $product;
		$product = wc_get_product( $this->ids['variable'] );
		ob_start();
		ButtonAndList::print_loop();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Choose options', $html );
		$this->assertStringNotContainsString( 'perfquote-add', $html );
	}

	public function test_served_asset_sizes_are_within_budget() {
		$this->assertLessThanOrEqual( 3072, filesize( PERFQUOTE_DIR . '/assets/quote.js' ) );
		$this->assertLessThanOrEqual( 1024, filesize( PERFQUOTE_DIR . '/assets/quote.css' ) );
	}

	public function test_button_hooks_make_at_most_one_query() {
		$this->flag_product( $this->ids['simple'] );
		$product = wc_get_product( $this->ids['simple'] );
		// A product page has loaded the product's meta, the theme and the permalink options before the summary.
		$this->ours( $product );
		$this->reset_page();
		Settings::flush();
		QuoteOnly::flush();
		$queries = array();
		$log     = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $log );
		$this->ours( $product );
		remove_filter( 'query', $log );
		$this->assertLessThanOrEqual( 1, count( $queries ), implode( "\n", $queries ) );
	}
}
