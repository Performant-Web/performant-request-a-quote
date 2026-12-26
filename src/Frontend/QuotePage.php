<?php
/**
 * Frontend\QuotePage: the quote page block and [perfquote_page], the request form, its no-JavaScript fallback and
 * the page's creation (SPEC §9, §11, §14, F1, F2).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Frontend;

use Performant\RequestAQuote\Accept\AcceptPage;
use Performant\RequestAQuote\Catalog\QuoteOnly;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Request\FormHandler;
use Performant\RequestAQuote\Request\SpamGuard;
use Performant\RequestAQuote\Settings;
use WC_Product;

// phpcs:disable WordPress.Security.NonceVerification -- A public form: guarded by SpamGuard, not a nonce (F1: same HTML for everyone).

/**
 * Prints the list and form. The HTML is the same for every visitor (F1); only `?product=ID`, for browsers without
 * JavaScript, adds that product and a token, and then the page is sent uncacheable.
 */
final class QuotePage {

	const SHORTCODE = 'perfquote_page';
	const BLOCK     = 'performant-request-a-quote/quote-page';
	const ACTION    = 'perfquote_request';
	const RESULT    = 'perfquote_result';
	const FIELDS    = array( 'name', 'email', 'note', 'lines' );
	const HANDLE    = 'perfquote-page';

	/**
	 * Whether this request was made uncacheable (tests read it: headers are already sent there).
	 *
	 * @var bool
	 */
	public static $no_cache = false;

	/**
	 * Hook the shortcode, the block, the no-JavaScript post and, in the admin, the page creation.
	 */
	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'render' ) );
		if ( did_action( 'init' ) ) {
			self::register_block();
		} else {
			add_action( 'init', array( self::class, 'register_block' ) );
		}
		add_action( 'template_redirect', array( self::class, 'maybe_no_cache' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_post' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'handle_post' ) );
		if ( is_admin() ) {
			add_action( 'woocommerce_admin_process_product_object', array( self::class, 'after_product_save' ), 20 );
			add_action( 'created_product_cat', array( self::class, 'after_term_save' ), 20 );
			add_action( 'edited_product_cat', array( self::class, 'after_term_save' ), 20 );
		}
	}

	/**
	 * The dynamic block, rendered by render().
	 */
	public static function register_block(): void {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ) {
			register_block_type( dirname( PERFQUOTE_FILE ) . '/blocks/quote-page', array( 'render_callback' => array( self::class, 'render' ) ) );
		}
	}

	/**
	 * The list region, the empty-list text for browsers without JavaScript, and the form.
	 */
	public static function render(): string {
		if ( isset( $_GET[ AcceptPage::QUERY ] ) ) {
			wp_enqueue_style( self::HANDLE, plugins_url( 'assets/quote-page.css', PERFQUOTE_FILE ), array(), PERFQUOTE_VERSION );
			return AcceptPage::render( AcceptPage::token() );
		}
		self::enqueue();

		$guard   = new SpamGuard();
		$line    = self::requested_line();
		$token   = '';
		$hidden  = '';
		$product = '';
		if ( null !== $line ) {
			self::no_cache();
			$token   = $guard->issue_token();
			$product = sprintf( '<p class="perfquote-single">%s &times; 1</p>', esc_html( $line['name'] ) );
			foreach ( array( 'product_id', 'variation_id', 'quantity' ) as $key ) {
				$hidden .= sprintf( '<input type="hidden" name="lines[0][%s]" value="%d" />', $key, $line[ $key ] );
			}
		}
		$field = static function ( string $name, string $label, string $input ): string {
			return sprintf( '<p class="perfquote-field"><label for="perfquote-%1$s">%2$s</label>%3$s</p>', $name, esc_html( $label ), $input );
		};

		return '<div class="perfquote-page">'
			. self::result_message()
			. ( null === $line ? self::gone_notice() : '' )
			. '<div class="perfquote-list" aria-live="polite"></div>'
			. ( '' === $product ? '<noscript><p>' . esc_html__( 'Your quote list is empty.', 'performant-request-a-quote' ) . '</p></noscript>' : $product )
			. sprintf( '<form class="perfquote-form" method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) )
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />'
			. $field( 'name', __( 'Your name', 'performant-request-a-quote' ), '<input type="text" id="perfquote-name" name="name" required maxlength="200" autocomplete="name" />' )
			. $field( 'email', __( 'Email', 'performant-request-a-quote' ), '<input type="email" id="perfquote-email" name="email" required maxlength="100" autocomplete="email" />' )
			. $field( 'note', __( 'Anything we should know? (optional)', 'performant-request-a-quote' ), '<textarea id="perfquote-note" name="note" maxlength="2000" rows="4"></textarea>' )
			. sprintf( '<p class="perfquote-trap" aria-hidden="true"><input type="text" name="%s" value="" tabindex="-1" autocomplete="off" /></p>', esc_attr( $guard->honeypot_name() ) )
			. sprintf( '<input type="hidden" name="%s" value="%s" />', esc_attr( SpamGuard::FIELD ), esc_attr( $token ) )
			. $hidden
			. '<p><button type="submit" class="perfquote-send button wp-element-button">' . esc_html__( 'Send request', 'performant-request-a-quote' ) . '</button></p>'
			. '<p class="perfquote-status" role="status"></p>'
			. '</form></div>';
	}

	/**
	 * On a page with the shortcode or block opened with `?product=ID`, send no-cache headers before any output.
	 */
	public static function maybe_no_cache(): void {
		if ( ! isset( $_GET['product'] ) || ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( $post instanceof \WP_Post && ( has_shortcode( $post->post_content, self::SHORTCODE ) || has_block( self::BLOCK, $post ) ) ) {
			self::no_cache();
		}
	}

	/**
	 * The admin-post handler for the form without JavaScript: run FormHandler, then redirect with the status only.
	 */
	public static function handle_post(): void {
		wp_safe_redirect( self::process( wp_unslash( $_POST ) ), 303 );
		exit;
	}

	/**
	 * Run a posted form and return where to send the visitor.
	 *
	 * @param array<string,mixed> $post Posted fields, unslashed.
	 */
	public static function process( array $post ): string {
		$guard = new SpamGuard();
		$keys  = array_merge( self::FIELDS, array( SpamGuard::FIELD, $guard->honeypot_name() ) );
		$input = array_intersect_key( $post, array_flip( $keys ) );

		$result = ( new FormHandler( new Repository(), $guard ) )->handle( $input );
		$args   = array( self::RESULT => $result['status'] );
		if ( isset( $result['field'] ) ) {
			$args['perfquote_field'] = $result['field'];
		}
		$page = Settings::quote_page_url();
		return add_query_arg( $args, '' !== $page ? $page : home_url( '/' ) );
	}

	/**
	 * Make sure a published quote page exists; create "Request a quote" with the block when none is chosen (§14).
	 *
	 * @return int The page id.
	 */
	public static function ensure(): int {
		$id   = (int) Settings::get( 'quote_page' );
		$page = $id > 0 ? get_post( $id ) : null;
		if ( $page instanceof \WP_Post && 'page' === $page->post_type && 'publish' === $page->post_status ) {
			return $id;
		}
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'Request a quote', 'performant-request-a-quote' ),
				'post_content' => '<!-- wp:' . self::BLOCK . ' /-->',
			)
		);
		if ( $id <= 0 ) {
			return 0;
		}
		Settings::save( array( 'quote_page' => $id ) );
		return $id;
	}

	/**
	 * After a product save that leaves it quote-only, make sure the page exists.
	 *
	 * @param mixed $product The product being saved.
	 */
	public static function after_product_save( $product ): void {
		if ( $product instanceof WC_Product && 'yes' === $product->get_meta( QuoteOnly::META_KEY ) ) {
			self::ensure();
		}
	}

	/**
	 * After a category save that leaves it quote-only, make sure the page exists.
	 *
	 * @param mixed $term_id The term id.
	 */
	public static function after_term_save( $term_id ): void {
		if ( 'yes' === get_term_meta( absint( $term_id ), QuoteOnly::META_KEY, true ) ) {
			self::ensure();
		}
	}

	/**
	 * Send no-cache headers once, so a page cache never stores a printed token.
	 */
	private static function no_cache(): void {
		if ( ! self::$no_cache ) {
			self::$no_cache = true;
			nocache_headers();
		}
	}

	/**
	 * The product named by `?product=ID` (and `variation`), when it can be quoted; else null.
	 *
	 * @return array{product_id:int,variation_id:int,quantity:int,name:string}|null
	 */
	private static function requested_line(): ?array {
		$id      = isset( $_GET['product'] ) ? absint( $_GET['product'] ) : 0;
		$product = $id > 0 ? wc_get_product( $id ) : null;
		if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() ) {
			return null;
		}
		$variation = isset( $_GET['variation'] ) ? absint( $_GET['variation'] ) : 0;
		$child     = $variation > 0 ? wc_get_product( $variation ) : null;
		$matches   = $child instanceof WC_Product && $child->get_parent_id() === $id;
		$variation = $matches ? $variation : 0; // A variation of another product is dropped, not quoted.
		$name      = $matches ? $child->get_name() : $product->get_name();
		return array(
			'product_id'   => $id,
			'variation_id' => $variation,
			'quantity'     => 1,
			'name'         => $name,
		);
	}

	/**
	 * When `?product=ID` names a product that was dropped (draft, private, trashed), say so without its name:
	 * an unpublished product's title is not for guests (SPEC F2). Call only when requested_line() gave null.
	 */
	private static function gone_notice(): string {
		$id = isset( $_GET['product'] ) ? absint( $_GET['product'] ) : 0;
		if ( $id <= 0 || ! wc_get_product( $id ) instanceof WC_Product ) {
			return '';
		}
		return '<p class="perfquote-notice" role="status">' . esc_html__( 'This product is no longer available.', 'performant-request-a-quote' ) . '</p>';
	}

	/**
	 * The message for `?perfquote_result=`, the same text FormHandler gives; '' for none or an unknown status.
	 */
	private static function result_message(): string {
		$status   = isset( $_GET[ self::RESULT ] ) ? sanitize_key( $_GET[ self::RESULT ] ) : '';
		$field    = isset( $_GET['perfquote_field'] ) ? sanitize_key( $_GET['perfquote_field'] ) : '';
		$messages = array(
			'sent'    => __( 'Request sent', 'performant-request-a-quote' ),
			'empty'   => __( 'Your quote list is empty.', 'performant-request-a-quote' ),
			'refused' => __( 'Your request could not be sent. Please try again in a few minutes.', 'performant-request-a-quote' ),
			'full'    => __( "This store can't take quote requests right now. Please contact the store directly.", 'performant-request-a-quote' ),
			'error'   => __( 'Your request could not be saved. Please try again.', 'performant-request-a-quote' ),
			'name'    => __( 'Please enter your name.', 'performant-request-a-quote' ),
			'email'   => __( 'Please enter a valid email address.', 'performant-request-a-quote' ),
			'note'    => __( 'Your note is too long. Please keep it under 2,000 characters.', 'performant-request-a-quote' ),
			'lines'   => __( 'A quote request can have at most 100 products.', 'performant-request-a-quote' ),
		);
		$key      = 'invalid' === $status ? $field : $status;
		if ( ! isset( $messages[ $key ] ) ) {
			return '';
		}
		return '<p class="perfquote-result" role="status">' . esc_html( $messages[ $key ] ) . '</p>';
	}

	/**
	 * The page's own script and style, apart from the button's so product pages stay within budget (SPEC §10),
	 * with its text and routes: WooCommerce's public Store API and our own (design-guidance 16).
	 */
	private static function enqueue(): void {
		if ( wp_script_is( self::HANDLE, 'enqueued' ) ) {
			return;
		}
		$url = plugins_url( 'assets/', PERFQUOTE_FILE );
		wp_enqueue_script(
			self::HANDLE,
			$url . 'quote-page.js',
			array(),
			PERFQUOTE_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_enqueue_style( self::HANDLE, $url . 'quote-page.css', array(), PERFQUOTE_VERSION );
		wp_localize_script(
			self::HANDLE,
			'perfquotePage',
			array(
				'store'    => esc_url_raw( rest_url( 'wc/store/v1/products' ) ),
				'api'      => esc_url_raw( rest_url( FormHandler::REST_NAMESPACE . '/' ) ),
				'empty'    => __( 'Your quote list is empty.', 'performant-request-a-quote' ),
				/* translators: %s: product name. */
				'gone'     => __( '%s is no longer available.', 'performant-request-a-quote' ),
				'aProduct' => __( 'A product', 'performant-request-a-quote' ),
				'product'  => __( 'Product', 'performant-request-a-quote' ),
				'quantity' => __( 'Quantity', 'performant-request-a-quote' ),
				'remove'   => __( 'Remove', 'performant-request-a-quote' ),
				'failed'   => __( 'Your request could not be sent. Please try again in a few minutes.', 'performant-request-a-quote' ),
			)
		);
	}
}
