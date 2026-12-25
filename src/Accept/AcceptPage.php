<?php
/**
 * Accept\AcceptPage: the emailed link's quote view, the address form, accept and the redirect to order-pay
 * (SPEC §9, §13, F4, F5, F8).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Accept;

use Performant\RequestAQuote\Order\Converter;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\TokenService;
use Performant\RequestAQuote\Settings;
use WC_Order;
use WC_Product;
use WP_Error;

// phpcs:disable WordPress.Security.NonceVerification -- The token is the read permission; the post is checked in process().

/**
 * Renders inside the quote page's block and shortcode when the request has `perfquote`, so the link works in any theme.
 */
final class AcceptPage {

	const QUERY  = 'perfquote';
	const ACTION = 'perfquote_accept';

	/**
	 * The headers sent for this request (tests read them: headers are already sent there).
	 *
	 * @var array<string,string>
	 */
	public static $headers = array();

	/**
	 * The error of a post handled on the page itself, shown above the form with the entered values kept.
	 *
	 * @var string
	 */
	private static $error = '';

	/**
	 * Hook the headers, the redirects and the post.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'template_redirect' ), 5 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_post' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'handle_post' ) );
	}

	/**
	 * The accept link for a token.
	 *
	 * @param string $token Token.
	 */
	public static function url( string $token ): string {
		return add_query_arg( self::QUERY, $token, Settings::quote_page_url() );
	}

	/**
	 * Private headers on the accept page and on a quote order's pay page; then the post, or the pay redirect.
	 */
	public static function template_redirect(): void {
		if ( self::is_quote_pay_page() ) {
			self::private_headers();
			return;
		}
		if ( ! isset( $_GET[ self::QUERY ] ) ) {
			return;
		}
		self::private_headers();
		$token = self::token();
		if ( self::is_post() ) {
			$result = self::process( wp_unslash( $_POST ), $token );
			if ( isset( $result['redirect'] ) ) {
				wp_safe_redirect( $result['redirect'], 303 );
				exit;
			}
			self::$error = $result['error'] ?? '';
			return;
		}
		$url = self::pay_url( ( new TokenService( new Repository() ) )->find( $token ) );
		if ( '' !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * Whether this request posts the accept form.
	 */
	public static function is_post(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		return 'post' === $method && self::ACTION === $action;
	}

	/**
	 * The admin-post handler: on success to order-pay, on an error back to the link with the error's code.
	 */
	public static function handle_post(): void {
		$post   = wp_unslash( $_POST );
		$token  = isset( $post['perfquote'] ) ? (string) $post['perfquote'] : '';
		$result = self::process( $post, $token );
		$url    = $result['redirect'] ?? add_query_arg( 'perfquote_error', $result['code'] ?? '', self::url( $token ) );
		wp_safe_redirect( $url, 303 );
		exit;
	}

	/**
	 * Check and convert a posted form.
	 *
	 * @param array<string,mixed> $post  Posted fields, unslashed.
	 * @param string              $token The link's token.
	 * @return array{redirect?:string,error?:string,code?:string}
	 */
	public static function process( array $post, string $token ): array {
		$quote = ( new TokenService( new Repository() ) )->find( $token );
		$nonce = isset( $post['_perfquote_nonce'] ) ? (string) $post['_perfquote_nonce'] : '';
		if ( null === $quote || ! wp_verify_nonce( $nonce, self::nonce_action( $quote ) ) ) {
			return self::failure( new WP_Error( 'perfquote_not_sent' ) );
		}
		$lines    = ( new Repository() )->lines( (int) $quote['id'] );
		$billing  = self::address( $post, 'billing', true );
		$shipping = self::ships( $lines ) && ! empty( $post['ship_to_different_address'] ) ? self::address( $post, 'shipping', false ) : $billing;
		$invalid  = self::validate( $billing, 'billing' ) ?? self::validate( $shipping, 'shipping' );
		if ( null !== $invalid ) {
			return array(
				'error' => $invalid,
				'code'  => 'invalid',
			);
		}
		$order = ( new Converter( new Repository() ) )->convert( (int) $quote['id'], $billing, $shipping );
		if ( $order instanceof WC_Order ) {
			return array( 'redirect' => $order->get_checkout_payment_url() );
		}
		return self::failure( $order );
	}

	/**
	 * The view for a token: the quote and its form, "paid", or the one generic page.
	 *
	 * @param string $token Token from the link.
	 */
	public static function render( string $token ): string {
		$quote = ( new TokenService( new Repository() ) )->find( $token );
		$state = self::state( $quote );
		if ( 'paid' === $state ) {
			return '<div class="perfquote-accept"><p>' . esc_html__( 'This quote has been paid. Thank you.', 'performant-request-a-quote' ) . '</p></div>';
		}
		if ( 'accepted' === $state ) {
			return sprintf( '<div class="perfquote-accept"><p><a href="%s">%s</a></p></div>', esc_url( self::pay_url( $quote ) ), esc_html__( 'Continue to payment', 'performant-request-a-quote' ) );
		}
		if ( 'sent' !== $state || null === $quote ) {
			return self::generic();
		}
		return '<div class="perfquote-accept">' . self::message() . AcceptView::quote( $quote ) . AcceptView::form( $quote, $token, self::nonce_action( $quote ) ) . '</div>';
	}

	/**
	 * "This quote is no longer available." with the store's name and no quote data (F4, F5).
	 */
	public static function generic(): string {
		return '<div class="perfquote-accept"><p>' . esc_html__( 'This quote is no longer available.', 'performant-request-a-quote' ) . '</p><p>' . esc_html( get_bloginfo( 'name' ) ) . '</p></div>';
	}

	/**
	 * The token in the query, or ''.
	 */
	public static function token(): string {
		return isset( $_GET[ self::QUERY ] ) && is_string( $_GET[ self::QUERY ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY ] ) ) : '';
	}

	/**
	 * The nonce action: tied to the quote and its current token hash, so it is useless elsewhere or after a resend.
	 *
	 * @param array<string,mixed> $quote The quote.
	 */
	public static function nonce_action( array $quote ): string {
		return self::ACTION . '_' . (int) $quote['id'] . '_' . substr( (string) $quote['token_hash'], 0, 12 );
	}

	/**
	 * Whether any line's product needs shipping.
	 *
	 * @param array<int,array<string,mixed>> $lines Quote lines.
	 */
	public static function ships( array $lines ): bool {
		foreach ( $lines as $line ) {
			$product = wc_get_product( (int) ( $line['variation_id'] ? $line['variation_id'] : $line['product_id'] ) );
			if ( $product instanceof WC_Product && $product->needs_shipping() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What the link shows: sent, accepted (an unpaid order to pay), paid, or gone.
	 *
	 * @param array<string,mixed>|null $quote The quote, or null.
	 */
	private static function state( ?array $quote ): string {
		if ( null === $quote ) {
			return 'gone';
		}
		$expired = ! empty( $quote['expires_gmt'] ) && strtotime( $quote['expires_gmt'] . ' UTC' ) <= time();
		if ( 'sent' === $quote['status'] ) {
			return $expired ? 'gone' : 'sent';
		}
		if ( 'paid' === $quote['status'] ) {
			return 'paid';
		}
		return '' !== self::pay_url( $quote ) ? 'accepted' : 'gone';
	}

	/**
	 * The pay URL of an accepted quote's order that still needs payment and has not expired, or ''.
	 *
	 * @param array<string,mixed>|null $quote The quote, or null.
	 */
	private static function pay_url( ?array $quote ): string {
		if ( null === $quote || 'accepted' !== $quote['status'] || empty( $quote['order_id'] ) ) {
			return '';
		}
		$order   = wc_get_order( (int) $quote['order_id'] );
		$expires = $order instanceof WC_Order ? (int) $order->get_meta( '_perfquote_expires' ) : 0;
		if ( ! $order instanceof WC_Order || ! $order->needs_payment() || ( $expires > 0 && time() >= $expires ) ) {
			return '';
		}
		return $order->get_checkout_payment_url();
	}

	/**
	 * One address from the post, WooCommerce keys without the prefix.
	 *
	 * @param array<string,mixed> $post        Posted fields.
	 * @param string              $type        'billing' or 'shipping'.
	 * @param bool                $with_contact Whether email and phone belong to it.
	 * @return array<string,string>
	 */
	private static function address( array $post, string $type, bool $with_contact ): array {
		$keys = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );
		if ( $with_contact ) {
			$keys = array_merge( $keys, array( 'email', 'phone' ) );
		}
		$address = array();
		foreach ( $keys as $key ) {
			$value           = $post[ $type . '_' . $key ] ?? '';
			$address[ $key ] = is_string( $value ) ? sanitize_text_field( $value ) : '';
		}
		$address['email'] = isset( $address['email'] ) ? sanitize_email( $address['email'] ) : '';
		if ( ! $with_contact ) {
			unset( $address['email'] );
		}
		return $address;
	}

	/**
	 * Check an address with WooCommerce's rules; the first problem's message, or null.
	 *
	 * @param array<string,string> $address The address.
	 * @param string               $type    'billing' or 'shipping'.
	 */
	private static function validate( array $address, string $type ): ?string {
		$countries = WC()->countries;
		if ( ! isset( $countries->get_allowed_countries()[ $address['country'] ] ) ) {
			return __( 'Please choose a country.', 'performant-request-a-quote' );
		}
		foreach ( $countries->get_address_fields( $address['country'], $type . '_' ) as $key => $field ) {
			$name = substr( $key, strlen( $type ) + 1 );
			if ( ! empty( $field['required'] ) && '' === ( $address[ $name ] ?? '' ) ) {
				/* translators: %s: field label. */
				return sprintf( __( '%s is a required field.', 'performant-request-a-quote' ), wp_strip_all_tags( (string) ( $field['label'] ?? $name ) ) );
			}
		}
		if ( 'billing' === $type && ! is_email( $address['email'] ) ) {
			return __( 'Please enter a valid email address.', 'performant-request-a-quote' );
		}
		if ( '' !== $address['postcode'] && ! \WC_Validation::is_postcode( $address['postcode'], $address['country'] ) ) {
			return __( 'Please enter a valid postcode / ZIP.', 'performant-request-a-quote' );
		}
		return null;
	}

	/**
	 * The shopper's message for a refusal (provisional wording, issue #34), with its code.
	 *
	 * @param WP_Error $error The refusal.
	 * @return array{error:string,code:string}
	 */
	private static function failure( WP_Error $error ): array {
		$code = (string) $error->get_error_code();
		return array(
			'error' => self::text( $code, $error->get_error_data() ),
			'code'  => $code,
		);
	}

	/**
	 * The text for an error code.
	 *
	 * @param string $code Error code.
	 * @param mixed  $data Short lines' names, for perfquote_short.
	 */
	public static function text( string $code, $data = null ): string {
		if ( 'perfquote_short' === $code && is_array( $data ) && $data ) {
			$lines = array();
			foreach ( $data as $name ) {
				/* translators: %s: product name. */
				$lines[] = sprintf( __( '%s does not have enough stock left; please contact the store to change your quote.', 'performant-request-a-quote' ), (string) $name );
			}
			return implode( "\n", $lines );
		}
		$texts = array(
			'perfquote_no_shipping' => __( 'This store does not ship to that address.', 'performant-request-a-quote' ),
			'perfquote_in_progress' => __( 'Your order is being created. Please reload this page in a moment.', 'performant-request-a-quote' ),
			'perfquote_not_sent'    => __( 'This quote is no longer available.', 'performant-request-a-quote' ),
			'perfquote_expired'     => __( 'This quote is no longer available.', 'performant-request-a-quote' ),
			'perfquote_unavailable' => __( 'This quote is no longer available.', 'performant-request-a-quote' ),
			'perfquote_currency'    => __( 'This quote is no longer available.', 'performant-request-a-quote' ),
		);
		return $texts[ $code ] ?? __( 'We could not create your order, please try again or contact the store', 'performant-request-a-quote' );
	}

	/**
	 * The error above the form: from a post on the page, or the code an admin-post redirect carried.
	 */
	private static function message(): string {
		$text = self::$error;
		if ( '' === $text && isset( $_GET['perfquote_error'] ) ) {
			$code = sanitize_key( wp_unslash( $_GET['perfquote_error'] ) );
			$text = 'invalid' === $code ? __( 'Please check your address.', 'performant-request-a-quote' ) : self::text( $code );
		}
		return '' === $text ? '' : '<div class="perfquote-result" role="alert"><p>' . nl2br( esc_html( $text ) ) . '</p></div>';
	}

	/**
	 * Whether this is the order-pay page of an order made from a quote.
	 */
	private static function is_quote_pay_page(): bool {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) ) {
			return false;
		}
		$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
		return $order instanceof WC_Order && (int) $order->get_meta( '_perfquote_quote_id' ) > 0;
	}

	/**
	 * No caching, no indexing, no referrer (SPEC §13).
	 */
	public static function private_headers(): void {
		$headers = wp_get_nocache_headers() + array(
			'X-Robots-Tag'    => 'noindex, nofollow',
			'Referrer-Policy' => 'no-referrer',
		);
		foreach ( $headers as $name => $value ) {
			self::$headers[ $name ] = (string) $value;
			if ( ! headers_sent() && '' !== (string) $value ) {
				header( $name . ': ' . $value );
			}
		}
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
	}
}
