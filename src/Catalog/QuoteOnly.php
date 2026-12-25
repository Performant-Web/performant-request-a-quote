<?php
/**
 * Quote-only products: the flag, the hidden price and add to cart, the blocked purchase (SPEC §9, F1).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Catalog;

use WC_Product;

/**
 * Reads the quote-only flag of a product (its own, or one of its categories or their ancestors) and filters
 * WooCommerce so a quote-only product shows no price and can't be bought. Every filter returns its input
 * unchanged for any other product (SPEC §6.9).
 */
final class QuoteOnly {

	/**
	 * The product and term meta key; 'yes' means on.
	 */
	const META_KEY = '_perfquote_only';

	/**
	 * Product types that are never quote-only in v0.1 (SPEC §11).
	 */
	const UNSUPPORTED_TYPES = array( 'subscription', 'variable-subscription', 'composite' );

	/**
	 * The WooCommerce filters and their callbacks: hook => array( method, accepted args ).
	 */
	const FILTERS = array(
		'woocommerce_is_purchasable'           => array( 'filter_purchasable', 2 ),
		'woocommerce_variation_is_purchasable' => array( 'filter_purchasable', 2 ),
		'woocommerce_get_price_html'           => array( 'filter_price_html', 2 ),
		'woocommerce_available_variation'      => array( 'filter_available_variation', 3 ),
		'woocommerce_structured_data_product'  => array( 'filter_structured_data', 2 ),
	);

	/**
	 * Results for this request, by product id.
	 *
	 * @var array<int,bool>
	 */
	private static array $memo = array();

	/**
	 * How many times suspend() was called without resume().
	 *
	 * @var int
	 */
	private static int $suspended = 0;

	/**
	 * Let quote-only products be purchasable while the order converter builds an order (SPEC §9).
	 */
	public static function suspend(): void {
		++self::$suspended;
	}

	/**
	 * End one suspend().
	 */
	public static function resume(): void {
		self::$suspended = max( 0, self::$suspended - 1 );
	}

	/**
	 * Attach the filters.
	 */
	public static function register(): void {
		foreach ( self::FILTERS as $hook => $callback ) {
			add_filter( $hook, array( self::class, $callback[0] ), 10, $callback[1] );
		}
		// A flag saved during the request (the product or category screen) must not read a stale answer.
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta', 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'forget_on_meta_change' ), 10, 3 );
		}
	}

	/**
	 * Detach the filters.
	 */
	public static function unregister(): void {
		foreach ( self::FILTERS as $hook => $callback ) {
			remove_filter( $hook, array( self::class, $callback[0] ), 10 );
		}
	}

	/**
	 * Drop the remembered answers.
	 */
	public static function flush(): void {
		self::$memo = array();
	}

	/**
	 * Drop the remembered answers when a quote-only flag changes.
	 *
	 * @param mixed $meta_ids  Meta id(s).
	 * @param mixed $object_id Post or term id.
	 * @param mixed $meta_key  Meta key.
	 */
	public static function forget_on_meta_change( $meta_ids, $object_id, $meta_key ): void {
		if ( self::META_KEY === $meta_key ) {
			self::flush();
		}
	}

	/**
	 * Whether the product is quote-only. A variation follows its parent; unsupported types never are, whatever
	 * the filter says.
	 *
	 * @param WC_Product $product The product.
	 */
	public static function is_quote_only( WC_Product $product ): bool {
		$id = $product->get_id();
		if ( 0 === $id ) {
			// An unsaved product has no id to remember it by.
			self::$memo = array_diff_key( self::$memo, array( 0 => true ) );
		}
		if ( ! isset( self::$memo[ $id ] ) ) {
			$main = self::main_product( $product );
			if ( in_array( $main->get_type(), self::UNSUPPORTED_TYPES, true ) ) {
				self::$memo[ $id ] = false;
				return false;
			}
			/**
			 * Filters whether a product is quote-only.
			 *
			 * @param bool       $is      Whether the product or one of its categories is flagged.
			 * @param WC_Product $product The product.
			 */
			self::$memo[ $id ] = (bool) apply_filters( 'perfquote_quote_only', self::flagged( $main ), $product );
		}
		return self::$memo[ $id ];
	}

	/**
	 * The product's purchasable answer, false when quote-only.
	 *
	 * @param mixed $purchasable WooCommerce's answer.
	 * @param mixed $product     The product.
	 * @return mixed
	 */
	public static function filter_purchasable( $purchasable, $product ) {
		return self::applies( $product ) ? false : $purchasable;
	}

	/**
	 * The price HTML, empty when quote-only.
	 *
	 * @param mixed $html    WooCommerce's price HTML.
	 * @param mixed $product The product.
	 * @return mixed
	 */
	public static function filter_price_html( $html, $product ) {
		return self::applies( $product ) ? '' : $html;
	}

	/**
	 * A variation's data for the variable product form, without its price when quote-only.
	 *
	 * @param mixed $data      The variation's data.
	 * @param mixed $variable  The variable product.
	 * @param mixed $variation The variation.
	 * @return mixed
	 */
	public static function filter_available_variation( $data, $variable, $variation ) {
		if ( is_array( $data ) && ( self::applies( $variation ) || self::applies( $variable ) ) ) {
			$data['price_html'] = '';
		}
		return $data;
	}

	/**
	 * The product's structured data, without its offers (and so its price) when quote-only.
	 *
	 * @param mixed $markup  The schema.org markup.
	 * @param mixed $product The product.
	 * @return mixed
	 */
	public static function filter_structured_data( $markup, $product ) {
		if ( is_array( $markup ) && self::applies( $product ) ) {
			unset( $markup['offers'] );
		}
		return $markup;
	}

	/**
	 * Whether a filter's product argument is a quote-only product.
	 *
	 * @param mixed $product The filter's argument.
	 */
	private static function applies( $product ): bool {
		return $product instanceof WC_Product && self::is_quote_only( $product ) && ! self::bypassed();
	}

	/**
	 * Whether quote-only products are bought normally right now: the converter is running, or this is the
	 * order-pay page of an order made from a quote (F6). Orders without our meta change nothing (Must never 9).
	 */
	private static function bypassed(): bool {
		if ( self::$suspended > 0 ) {
			return true;
		}
		if ( ! function_exists( 'is_checkout_pay_page' ) || ! is_checkout_pay_page() ) {
			return false;
		}
		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
		return $order && '' !== (string) $order->get_meta( '_perfquote_quote_id' );
	}

	/**
	 * The product whose flag and categories count: the parent of a variation, else the product.
	 *
	 * @param WC_Product $product The product.
	 */
	private static function main_product( WC_Product $product ): WC_Product {
		if ( $product->is_type( 'variation' ) && $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof WC_Product ) {
				return $parent;
			}
		}
		return $product;
	}

	/**
	 * Whether the product, one of its categories or one of their ancestors carries the flag.
	 *
	 * @param WC_Product $product A product that is not a variation.
	 */
	private static function flagged( WC_Product $product ): bool {
		if ( 'yes' === $product->get_meta( self::META_KEY ) ) {
			return true;
		}
		foreach ( $product->get_category_ids() as $term_id ) {
			$term_ids = array_merge( array( (int) $term_id ), get_ancestors( (int) $term_id, 'product_cat', 'taxonomy' ) );
			foreach ( $term_ids as $id ) {
				if ( 'yes' === get_term_meta( $id, self::META_KEY, true ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
