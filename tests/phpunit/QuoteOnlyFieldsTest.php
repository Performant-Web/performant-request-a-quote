<?php
/**
 * Catalog\QuoteOnlyFields: the Quote only checkboxes (F1).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Catalog\QuoteOnly;
use Performant\RequestAQuote\Catalog\QuoteOnlyFields;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WC_Product_Simple;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.NonceVerification, WordPress.NamingConventions.PrefixAllGlobals -- Tests set $_POST directly.

/**
 * Covers the product and category fields.
 */
class QuoteOnlyFieldsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		QuoteOnlyFields::register();
		QuoteOnly::flush();
	}

	public function tear_down() {
		$_POST = array();
		parent::tear_down();
	}

	private function product( bool $flagged ): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( 'Field test' );
		if ( $flagged ) {
			$product->update_meta_data( '_perfquote_only', 'yes' );
		}
		$product->save();
		return $product;
	}

	private function general_tab( WC_Product_Simple $product ): string {
		global $product_object;
		$product_object = $product; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		ob_start();
		do_action( 'woocommerce_product_options_general_product_data' );
		return (string) ob_get_clean();
	}

	public function test_general_tab_checkbox_follows_flag() {
		$on = $this->general_tab( $this->product( true ) );
		$this->assertStringContainsString( 'Quote only', $on );
		$this->assertMatchesRegularExpression( '/id="_perfquote_only"[^>]*checked/', $on );
		$this->assertDoesNotMatchRegularExpression( '/id="_perfquote_only"[^>]*checked/', $this->general_tab( $this->product( false ) ) );
	}

	public function test_product_save_sets_and_clears_flag() {
		$product                  = $this->product( false );
		$_POST['_perfquote_only'] = 'yes';
		do_action( 'woocommerce_admin_process_product_object', $product );
		$product->save();
		$this->assertSame( 'yes', wc_get_product( $product->get_id() )->get_meta( '_perfquote_only' ) );
		$this->assertTrue( QuoteOnly::is_quote_only( wc_get_product( $product->get_id() ) ) );

		unset( $_POST['_perfquote_only'] );
		do_action( 'woocommerce_admin_process_product_object', $product );
		$product->save();
		$this->assertSame( '', wc_get_product( $product->get_id() )->get_meta( '_perfquote_only' ) );
		$this->assertFalse( QuoteOnly::is_quote_only( wc_get_product( $product->get_id() ) ) );
	}

	public function test_category_forms_print_checkbox() {
		$term = self::factory()->term->create_and_get( array( 'taxonomy' => 'product_cat' ) );
		ob_start();
		do_action( 'product_cat_add_form_fields', 'product_cat' );
		$add = (string) ob_get_clean();
		ob_start();
		do_action( 'product_cat_edit_form_fields', $term, 'product_cat' );
		$edit = (string) ob_get_clean();
		foreach ( array( $add, $edit ) as $html ) {
			$this->assertStringContainsString( 'name="perfquote_only"', $html );
			$this->assertStringContainsString( 'name="perfquote_term_form"', $html );
		}
		update_term_meta( $term->term_id, '_perfquote_only', 'yes' );
		ob_start();
		do_action( 'product_cat_edit_form_fields', $term, 'product_cat' );
		$this->assertMatchesRegularExpression( '/name="perfquote_only"[^>]*checked/', (string) ob_get_clean() );
	}

	public function test_category_save_needs_marker_and_capability() {
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );

		$this->log_in_term_editor();
		$_POST = array(
			'perfquote_term_form' => '1',
			'perfquote_only'      => 'yes',
		);
		do_action( 'edited_product_cat', $term_id );
		$this->assertSame( 'yes', get_term_meta( $term_id, '_perfquote_only', true ) );

		// No marker: wp_update_term() from code leaves the flag.
		$_POST = array();
		wp_update_term( $term_id, 'product_cat', array( 'name' => 'Renamed' ) );
		$this->assertSame( 'yes', get_term_meta( $term_id, '_perfquote_only', true ) );

		// A subscriber changes nothing.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_POST = array( 'perfquote_term_form' => '1' );
		do_action( 'edited_product_cat', $term_id );
		$this->assertSame( 'yes', get_term_meta( $term_id, '_perfquote_only', true ) );

		// Marker without the box, as a shop manager, deletes it.
		$this->log_in_term_editor();
		do_action( 'edited_product_cat', $term_id );
		$this->assertSame( '', get_term_meta( $term_id, '_perfquote_only', true ) );
	}

	/**
	 * Log in a user with the term capabilities a shop manager has (the role isn't installed in tests).
	 */
	private function log_in_term_editor(): void {
		$user = new \WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( array( 'manage_product_terms', 'edit_product_terms' ) as $cap ) {
			$user->add_cap( $cap );
		}
		wp_set_current_user( $user->ID );
	}

	public function test_fields_hook_only_the_product_and_term_screens() {
		$this->assertNotFalse( has_action( 'woocommerce_product_options_general_product_data', array( QuoteOnlyFields::class, 'render_product_field' ) ) );
		$this->assertNotFalse( has_action( 'product_cat_add_form_fields', array( QuoteOnlyFields::class, 'render_term_add_field' ) ) );
		$this->assertNotFalse( has_action( 'product_cat_edit_form_fields', array( QuoteOnlyFields::class, 'render_term_edit_field' ) ) );
		foreach ( array( 'wp_footer', 'admin_footer', 'admin_init' ) as $hook ) {
			$this->assertFalse( has_action( $hook, array( QuoteOnlyFields::class, 'render_product_field' ) ) );
			$this->assertFalse( has_action( $hook, array( QuoteOnlyFields::class, 'render_term_add_field' ) ) );
		}
	}
}
