<?php
/**
 * The Quote only checkboxes on the product and product category screens (SPEC §9, F1).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Catalog;

use WC_Product;

/**
 * Admin fields that set the flag QuoteOnly reads. Product saves go through WooCommerce's CRUD, which has
 * already checked its nonce and the user's capability; category saves check edit_term here.
 */
final class QuoteOnlyFields {

	/**
	 * Hidden marker that says the request came from the category form.
	 */
	const TERM_MARKER = 'perfquote_term_form';

	/**
	 * Attach the admin hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( self::class, 'render_product_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save_product_field' ) );
		add_action( 'product_cat_add_form_fields', array( self::class, 'render_term_add_field' ) );
		add_action( 'product_cat_edit_form_fields', array( self::class, 'render_term_edit_field' ) );
		add_action( 'created_product_cat', array( self::class, 'save_term_field' ) );
		add_action( 'edited_product_cat', array( self::class, 'save_term_field' ) );
	}

	/**
	 * The checkbox in the product data panel's General tab.
	 */
	public static function render_product_field(): void {
		global $product_object;
		$on = $product_object instanceof WC_Product && 'yes' === $product_object->get_meta( QuoteOnly::META_KEY );
		woocommerce_wp_checkbox(
			array(
				'id'          => QuoteOnly::META_KEY,
				'label'       => esc_html__( 'Quote only', 'performant-request-a-quote' ),
				'description' => esc_html__( 'Hide the price and Add to cart. Shoppers can still request a quote.', 'performant-request-a-quote' ),
				'value'       => $on ? 'yes' : 'no',
			)
		);
	}

	/**
	 * Store the product checkbox on the product object; WooCommerce saves it.
	 *
	 * @param mixed $product The product being saved.
	 */
	public static function save_product_field( $product ): void {
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified its nonce and the capability before this hook.
		if ( isset( $_POST[ QuoteOnly::META_KEY ] ) ) {
			$product->update_meta_data( QuoteOnly::META_KEY, 'yes' );
		} else {
			$product->delete_meta_data( QuoteOnly::META_KEY );
		}
	}

	/**
	 * The checkbox on the add category form.
	 */
	public static function render_term_add_field(): void {
		echo '<div class="form-field">';
		self::term_checkbox( false );
		echo '</div>';
	}

	/**
	 * The checkbox on the edit category form.
	 *
	 * @param mixed $term The category being edited.
	 */
	public static function render_term_edit_field( $term ): void {
		$on = $term instanceof \WP_Term && 'yes' === get_term_meta( $term->term_id, QuoteOnly::META_KEY, true );
		echo '<tr class="form-field"><th scope="row">' . esc_html__( 'Quote only', 'performant-request-a-quote' ) . '</th><td>';
		self::term_checkbox( $on, false );
		echo '</td></tr>';
	}

	/**
	 * Save the category checkbox, only from the category form and only for a user who can edit the term.
	 *
	 * @param mixed $term_id The term id.
	 */
	public static function save_term_field( $term_id ): void {
		$term_id = absint( $term_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Core verified the term form's nonce before this hook; the marker keeps other saves out.
		if ( 0 === $term_id || ! isset( $_POST[ self::TERM_MARKER ] ) || ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- As above.
		if ( isset( $_POST['perfquote_only'] ) ) {
			update_term_meta( $term_id, QuoteOnly::META_KEY, 'yes' );
		} else {
			delete_term_meta( $term_id, QuoteOnly::META_KEY );
		}
	}

	/**
	 * The category checkbox, its description and the marker.
	 *
	 * @param bool $on         Whether the flag is on.
	 * @param bool $with_label Whether to print the label (the edit form has it in its own cell).
	 */
	private static function term_checkbox( bool $on, bool $with_label = true ): void {
		echo '<input type="hidden" name="' . esc_attr( self::TERM_MARKER ) . '" value="1" />';
		echo '<label for="perfquote_only"><input type="checkbox" name="perfquote_only" id="perfquote_only" value="yes" ' . checked( $on, true, false ) . ' /> ';
		if ( $with_label ) {
			echo esc_html__( 'Quote only', 'performant-request-a-quote' );
		}
		echo '</label>';
		echo '<p class="description">' . esc_html__( 'Products in this category and its subcategories hide the price and Add to cart.', 'performant-request-a-quote' ) . '</p>';
	}
}
