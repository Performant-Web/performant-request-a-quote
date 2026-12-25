<?php
/**
 * Frontend\ButtonAndList: the Add to quote button on products, loops and blocks; the list lives in the browser
 * (SPEC §9, F1).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Frontend;

use Performant\RequestAQuote\Catalog\QuoteOnly;
use Performant\RequestAQuote\Settings;
use WC_Product;
use WC_Product_Variable;

/**
 * Prints the button where a product may be quoted, and enqueues the script and style only there (Must never 8).
 * The HTML is the same for every visitor, so full-page caches keep working (F1).
 */
final class ButtonAndList {

	const HANDLE = 'perfquote-quote';

	/**
	 * Products already given a button on this page, by id.
	 *
	 * @var array<int,true>
	 */
	private static $printed = array();

	/**
	 * Hook the places a button goes. Front end only; called after WooCommerce has loaded.
	 */
	public static function register(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'register_assets' ) );
		add_action( 'woocommerce_single_product_summary', array( self::class, 'print_single' ), 31 );
		add_action( 'woocommerce_after_shop_loop_item', array( self::class, 'print_loop' ), 11 );
		add_filter( 'render_block_woocommerce/product-button', array( self::class, 'append_to_block' ), 10, 3 );
		add_filter( 'render_block_woocommerce/add-to-cart-form', array( self::class, 'append_to_block' ), 10, 3 );
	}

	/**
	 * Remove the hooks (tests).
	 */
	public static function unregister(): void {
		remove_action( 'wp_enqueue_scripts', array( self::class, 'register_assets' ) );
		remove_action( 'woocommerce_single_product_summary', array( self::class, 'print_single' ), 31 );
		remove_action( 'woocommerce_after_shop_loop_item', array( self::class, 'print_loop' ), 11 );
		remove_filter( 'render_block_woocommerce/product-button', array( self::class, 'append_to_block' ), 10 );
		remove_filter( 'render_block_woocommerce/add-to-cart-form', array( self::class, 'append_to_block' ), 10 );
		self::$printed = array();
	}

	/**
	 * Register the script and style; nothing is enqueued here.
	 */
	public static function register_assets(): void {
		if ( wp_script_is( self::HANDLE, 'registered' ) ) {
			return;
		}
		$url = plugins_url( 'assets/', PERFQUOTE_FILE );
		wp_register_script(
			self::HANDLE,
			$url . 'quote.js',
			array(),
			PERFQUOTE_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_style( self::HANDLE, $url . 'quote.css', array(), PERFQUOTE_VERSION );
	}

	/**
	 * The single product page's button.
	 */
	public static function print_single(): void {
		global $product;
		if ( $product instanceof WC_Product ) {
			echo self::html( $product, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html().
		}
	}

	/**
	 * A shop loop's button.
	 */
	public static function print_loop(): void {
		global $product;
		if ( $product instanceof WC_Product ) {
			echo self::html( $product, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html().
		}
	}

	/**
	 * Append the button after a product block's output.
	 *
	 * @param mixed $content  The block's HTML.
	 * @param mixed $block    The parsed block.
	 * @param mixed $instance The block instance.
	 * @return mixed
	 */
	public static function append_to_block( $content, $block = null, $instance = null ) {
		if ( ! is_string( $content ) || ! $instance instanceof \WP_Block ) {
			return $content;
		}
		$id      = (int) ( $instance->context['postId'] ?? 0 );
		$product = $id > 0 ? wc_get_product( $id ) : null;
		if ( ! $product instanceof WC_Product ) {
			return $content;
		}
		$is_loop = is_array( $block ) && 'woocommerce/product-button' === ( $block['blockName'] ?? '' );
		return $content . self::html( $product, $is_loop );
	}

	/**
	 * Whether the product gets a button (SPEC §11: never on unsupported types).
	 *
	 * @param WC_Product $product The product.
	 */
	public static function shows_for( WC_Product $product ): bool {
		if ( $product->get_id() <= 0 || in_array( $product->get_type(), QuoteOnly::UNSUPPORTED_TYPES, true ) ) {
			return false;
		}
		if ( '' === Settings::quote_page_url() ) {
			return false;
		}
		return 'all' === Settings::get( 'button' ) || QuoteOnly::is_quote_only( $product );
	}

	/**
	 * The button's HTML, once per product per page, and enqueues the assets; '' when there is none.
	 *
	 * @param WC_Product $product The product.
	 * @param bool       $is_loop Whether it is printed in a list of products.
	 */
	public static function html( WC_Product $product, bool $is_loop ): string {
		$id = $product->get_id();
		if ( isset( self::$printed[ $id ] ) || ! self::shows_for( $product ) ) {
			return '';
		}
		self::$printed[ $id ] = true;

		$url = Settings::quote_page_url();
		if ( $is_loop && $product instanceof WC_Product_Variable ) {
			$html = sprintf(
				'<a href="%s" class="perfquote-choose button wp-element-button">%s</a>',
				esc_url( $product->get_permalink() ),
				esc_html__( 'Choose options', 'performant-request-a-quote' )
			);
		} else {
			$html = sprintf(
				'%s<button type="button" class="perfquote-add button wp-element-button" data-product="%d" data-quote-url="%s">%s</button><span class="perfquote-notice" role="status"></span>',
				$product instanceof WC_Product_Variable ? self::variation_picker( $product ) : '',
				$id,
				esc_url( $url ),
				esc_html__( 'Add to quote', 'performant-request-a-quote' )
			);
		}
		$html = '<div class="perfquote-button">' . $html . '</div>';

		self::enqueue();

		/**
		 * Filters the Add to quote button's HTML. It must stay the same for every visitor (F1).
		 *
		 * @param string     $html    The HTML.
		 * @param WC_Product $product The product.
		 */
		return (string) apply_filters( 'perfquote_button_html', $html, $product );
	}

	/**
	 * Selects for a quote-only variable product, which has no WooCommerce variation form. A product with the form
	 * (not quote-only) gets none: the script reads WooCommerce's chosen variation instead.
	 *
	 * @param WC_Product_Variable $product The product.
	 */
	private static function variation_picker( WC_Product_Variable $product ): string {
		if ( ! QuoteOnly::is_quote_only( $product ) ) {
			return '';
		}
		$map = array();
		foreach ( $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( $child instanceof WC_Product && 'publish' === $child->get_status() ) {
				$map[] = array(
					'id' => $child_id,
					'a'  => (object) $child->get_attributes(),
				);
			}
		}
		$html = '';
		foreach ( $product->get_variation_attributes() as $attribute => $options ) {
			$name = sanitize_title( $attribute );
			$opts = '<option value="">' . esc_html( wc_attribute_label( $attribute, $product ) ) . '</option>';
			foreach ( $options as $option ) {
				$opts .= sprintf( '<option value="%s">%s</option>', esc_attr( $option ), esc_html( $option ) );
			}
			$html .= sprintf(
				'<select class="perfquote-attr" data-attr="%s" aria-label="%s">%s</select>',
				esc_attr( $name ),
				esc_attr( wc_attribute_label( $attribute, $product ) ),
				$opts
			);
		}
		return sprintf( '<span class="perfquote-variations" data-variations="%s">%s</span>', esc_attr( (string) wp_json_encode( $map ) ), $html );
	}

	/**
	 * Enqueue the script and style; they print in the footer when the button comes after wp_head.
	 */
	private static function enqueue(): void {
		if ( wp_script_is( self::HANDLE, 'enqueued' ) ) {
			return;
		}
		self::register_assets();
		wp_enqueue_script( self::HANDLE );
		wp_enqueue_style( self::HANDLE );
		wp_localize_script(
			self::HANDLE,
			'perfquoteText',
			array(
				'url'     => esc_url_raw( Settings::quote_page_url() ),
				'added'   => __( 'Added to your quote.', 'performant-request-a-quote' ),
				'view'    => __( 'View quote', 'performant-request-a-quote' ),
				'choose'  => __( 'Please choose product options first.', 'performant-request-a-quote' ),
				'full'    => __( 'Your quote list is full (100 products).', 'performant-request-a-quote' ),
				'blocked' => __( 'Your browser blocked the quote list. Please allow site storage, or contact the store.', 'performant-request-a-quote' ),
			)
		);
	}
}
