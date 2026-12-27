<?php
/**
 * Accept\AcceptPage: the accept link's view, headers and post (SPEC §9, §13, F4, F5, F8).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Accept\AcceptPage;
use Performant\RequestAQuote\Accept\AcceptView;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\TokenService;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.NonceVerification, WordPress.NamingConventions.PrefixAllGlobals -- Tests set $_GET directly.

/**
 * Covers AcceptPage.
 */
class AcceptPageTest extends WP_UnitTestCase {

	/**
	 * Store fixture ids.
	 *
	 * @var array<string,mixed>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		Lifecycle::install();
		StoreFixture::tax( false );
		$this->ids = StoreFixture::seed();
		StoreFixture::reset_stock();
		wc_update_product_stock( $this->ids['variations']['M'], 100 );
		AcceptPage::$headers = array();
	}

	public function tear_down() {
		$_GET = array();
		remove_filter( 'wp_robots', 'wp_robots_no_robots' );
		parent::tear_down();
	}

	/**
	 * A Sent quote with prices, a note and a token.
	 *
	 * @param array<string,mixed> $quote Columns.
	 * @return array{0:int,1:string} Quote id and token.
	 */
	private function sent( array $quote = array() ): array {
		$id   = QuoteFixture::create( 3 );
		$repo = new Repository();
		foreach ( $repo->lines( $id ) as $line ) {
			$repo->update_lines( $id, array( $line['id'] => array( 'unit_price' => '12.50' ) ) );
		}
		$repo->update(
			$id,
			$quote + array(
				'status'      => 'sent',
				'store_note'  => 'Thanks <b>for asking</b>',
				'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$token = ( new TokenService( $repo ) )->issue( $id );
		$this->assertIsString( $token );
		return array( $id, $token );
	}

	/**
	 * A valid post for a quote.
	 *
	 * @param int    $id    Quote id.
	 * @param string $token Token.
	 * @return array<string,string>
	 */
	private function post( int $id, string $token ): array {
		$quote = ( new Repository() )->get( $id );
		$post  = array( '_perfquote_nonce' => wp_create_nonce( AcceptPage::nonce_action( (array) $quote ) ) );
		foreach ( StoreFixture::address( 'us' ) as $key => $value ) {
			$post[ 'billing_' . $key ] = $value;
		}
		return $post;
	}

	private function orders(): int {
		$args = array(
			'limit'       => -1,
			'return'      => 'ids',
			'created_via' => 'perfquote',
		);
		return count( wc_get_orders( $args ) );
	}

	public function test_a_sent_quote_shows_lines_prices_note_expiry_and_the_form() {
		list( $id, $token ) = $this->sent();
		$html               = AcceptPage::render( $token );
		$repo               = new Repository();
		foreach ( $repo->lines( $id ) as $line ) {
			$this->assertStringContainsString( esc_html( $line['name'] ), $html );
		}
		$this->assertStringContainsString( '12.50', $html );
		$this->assertStringContainsString( 'Thanks &lt;b&gt;for asking&lt;/b&gt;', $html );
		$this->assertStringContainsString( 'Valid until', $html );
		$this->assertStringContainsString( 'Accept and continue', $html );
		$this->assertStringContainsString( 'name="billing_country"', $html );
		$this->assertStringContainsString( 'Ship to a different address?', $html );
		$this->assertStringContainsString( 'shopper@example.com', $html );
	}

	public function test_wrong_malformed_declined_and_expired_links_render_the_same_generic_page() {
		list( $declined, $declined_token ) = $this->sent();
		( new Repository() )->update( $declined, array( 'status' => 'declined' ) );

		list( , $expired_token ) = $this->sent( array( 'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );

		list( $closed, $closed_token ) = $this->sent();
		( new Repository() )->update( $closed, array( 'status' => 'closed' ) );

		$expected = AcceptPage::render( str_repeat( 'A', 43 ) );
		$this->assertStringContainsString( 'This quote is no longer available.', $expected );
		$this->assertStringNotContainsString( '12.50', $expected );
		foreach ( array( 'bad token<>', '', $declined_token, $expired_token, $closed_token ) as $token ) {
			$this->assertSame( $expected, AcceptPage::render( $token ) );
		}
	}

	public function test_the_link_sends_no_store_noindex_and_no_referrer() {
		list( , $token ) = $this->sent();

		$_GET[ AcceptPage::QUERY ] = $token;
		AcceptPage::template_redirect();
		$this->assertStringContainsString( 'no-store', AcceptPage::$headers['Cache-Control'] );
		$this->assertSame( 'noindex, nofollow', AcceptPage::$headers['X-Robots-Tag'] );
		$this->assertSame( 'no-referrer', AcceptPage::$headers['Referrer-Policy'] );
		$this->assertArrayHasKey( 'noindex', apply_filters( 'wp_robots', array() ) );
	}

	public function test_the_link_with_the_print_view_still_sends_no_store_noindex_and_no_referrer() {
		list( , $token ) = $this->sent();

		$_GET[ AcceptPage::QUERY ] = $token;
		AcceptPage::template_redirect();
		$html = AcceptPage::render( $token );
		$this->assertStringContainsString( 'perfquote-document', $html );
		$this->assertStringContainsString( 'perfquote-print', $html );
		$this->assertStringContainsString( 'no-store', AcceptPage::$headers['Cache-Control'] );
		$this->assertSame( 'noindex, nofollow', AcceptPage::$headers['X-Robots-Tag'] );
		$this->assertSame( 'no-referrer', AcceptPage::$headers['Referrer-Policy'] );
	}

	public function test_a_page_without_the_link_sends_nothing() {
		AcceptPage::template_redirect();
		$this->assertSame( array(), AcceptPage::$headers );
	}

	public function test_a_valid_post_creates_one_order_and_a_second_post_goes_to_the_same_pay_url() {
		list( $id, $token ) = $this->sent();
		$post               = $this->post( $id, $token );
		$first              = AcceptPage::process( $post, $token );
		$this->assertArrayHasKey( 'redirect', $first );
		$quote = ( new Repository() )->get( $id );
		$order = wc_get_order( (int) $quote['order_id'] );
		$this->assertSame( $order->get_checkout_payment_url(), $first['redirect'] );
		$this->assertSame( 'buyer@example.com', $order->get_billing_email() );

		$second = AcceptPage::process( $post, $token );
		$this->assertSame( $first['redirect'], $second['redirect'] );
		$this->assertSame( 1, $this->orders() );
	}

	public function test_a_bad_nonce_or_another_quotes_nonce_creates_nothing() {
		list( $id, $token )          = $this->sent();
		list( $other, $other_token ) = $this->sent();
		$post                        = $this->post( $id, $token );
		$post['_perfquote_nonce']    = 'nope';
		$this->assertArrayNotHasKey( 'redirect', AcceptPage::process( $post, $token ) );
		$this->assertArrayNotHasKey( 'redirect', AcceptPage::process( $this->post( $other, $other_token ), $token ) );
		$this->assertSame( 0, $this->orders() );
		$this->assertSame( 'sent', ( new Repository() )->get( $id )['status'] );
	}

	public function test_a_nonce_from_before_a_resend_is_refused() {
		list( $id, $token ) = $this->sent();
		$post               = $this->post( $id, $token );
		$new                = ( new TokenService( new Repository() ) )->issue( $id );
		$this->assertArrayNotHasKey( 'redirect', AcceptPage::process( $post, $new ) );
		$this->assertSame( 0, $this->orders() );
	}

	public function test_a_short_line_is_named_and_the_quote_stays_sent() {
		list( $id, $token ) = $this->sent();

		wc_update_product_stock( $this->ids['simple'], 0 );
		$result = AcceptPage::process( $this->post( $id, $token ), $token );
		$this->assertSame( 'perfquote_short', $result['code'] );
		$this->assertStringContainsString( wc_get_product( $this->ids['simple'] )->get_name(), $result['error'] );
		$this->assertSame( 'sent', ( new Repository() )->get( $id )['status'] );
		$this->assertSame( 0, $this->orders() );
	}

	public function test_a_missing_required_field_creates_nothing() {
		list( $id, $token )        = $this->sent();
		$post                      = $this->post( $id, $token );
		$post['billing_address_1'] = '';
		$result                    = AcceptPage::process( $post, $token );
		$this->assertSame( 'invalid', $result['code'] );
		$this->assertSame( 0, $this->orders() );
	}

	public function test_an_accepted_quote_links_to_its_pay_page_and_a_paid_one_says_thank_you() {
		list( $id, $token ) = $this->sent();
		$result             = AcceptPage::process( $this->post( $id, $token ), $token );
		$this->assertStringContainsString( esc_url( $result['redirect'] ), AcceptPage::render( $token ) );
		( new Repository() )->update( $id, array( 'status' => 'paid' ) );
		$this->assertStringContainsString( 'This quote has been paid. Thank you.', AcceptPage::render( $token ) );
	}

	/**
	 * Point the request at the order-pay endpoint of an order.
	 *
	 * @param int $order_id Order id.
	 */
	private function on_pay_page( int $order_id ): void {
		global $wp, $wp_query;
		$wp->query_vars['order-pay']       = (string) $order_id;
		$wp_query->query_vars['order-pay'] = (string) $order_id;
	}

	public function test_the_order_pay_page_of_a_quote_order_sends_private_headers_and_another_order_sends_none() {
		global $wp, $wp_query;
		list( $id, $token ) = $this->sent();
		$result             = AcceptPage::process( $this->post( $id, $token ), $token );
		$order_id           = (int) ( new Repository() )->get( $id )['order_id'];
		$this->assertArrayHasKey( 'redirect', $result );

		$plain = wc_create_order();
		$plain->save();
		$this->on_pay_page( $plain->get_id() );
		AcceptPage::template_redirect();
		$this->assertSame( array(), AcceptPage::$headers );

		$this->on_pay_page( $order_id );
		AcceptPage::template_redirect();
		unset( $wp->query_vars['order-pay'], $wp_query->query_vars['order-pay'] );
		$this->assertStringContainsString( 'no-store', AcceptPage::$headers['Cache-Control'] );
		$this->assertSame( 'noindex, nofollow', AcceptPage::$headers['X-Robots-Tag'] );
		$this->assertSame( 'no-referrer', AcceptPage::$headers['Referrer-Policy'] );
	}

	/**
	 * A post with the shipping box ticked and a shipping address.
	 *
	 * @param array<string,string> $post Valid post.
	 * @param string               $to   Fixture address name for shipping.
	 * @return array<string,string>
	 */
	private function with_shipping( array $post, string $to = 'de' ): array {
		$post['ship_to_different_address'] = '1';
		foreach ( StoreFixture::address( $to ) as $key => $value ) {
			$post[ 'shipping_' . $key ] = $value;
		}
		return $post;
	}

	public function test_a_different_shipping_address_is_used_for_the_order() {
		list( $id, $token ) = $this->sent();
		$result             = AcceptPage::process( $this->with_shipping( $this->post( $id, $token ) ), $token );
		$this->assertArrayHasKey( 'redirect', $result, wp_json_encode( $result ) );
		$order = wc_get_order( (int) ( new Repository() )->get( $id )['order_id'] );
		$this->assertSame( 'DE', $order->get_shipping_country() );
		$this->assertSame( 'Berlin', $order->get_shipping_city() );
		$this->assertSame( 'US', $order->get_billing_country() );
	}

	public function test_a_ticked_box_with_an_empty_required_shipping_field_creates_nothing_and_names_it() {
		list( $id, $token )         = $this->sent();
		$post                       = $this->with_shipping( $this->post( $id, $token ) );
		$post['shipping_address_1'] = '';
		$result                     = AcceptPage::process( $post, $token );
		$this->assertSame( 'invalid', $result['code'] );
		$this->assertSame( 'Street address is a required field.', $result['error'] );
		$this->assertSame( 0, $this->orders() );
	}

	public function test_an_unticked_box_ships_to_the_billing_address_whatever_is_in_the_shipping_fields() {
		list( $id, $token ) = $this->sent();
		$post               = $this->with_shipping( $this->post( $id, $token ) );
		unset( $post['ship_to_different_address'] );
		$this->assertArrayHasKey( 'redirect', AcceptPage::process( $post, $token ) );
		$order = wc_get_order( (int) ( new Repository() )->get( $id )['order_id'] );
		$this->assertSame( 'US', $order->get_shipping_country() );
		$this->assertSame( '1 Market Street', $order->get_shipping_address_1() );
	}

	public function test_a_store_that_does_not_ship_there_gives_the_no_shipping_message() {
		list( $id, $token ) = $this->sent();
		$post               = $this->with_shipping( $this->post( $id, $token ) );
				add_filter( 'woocommerce_package_rates', '__return_empty_array' );
		$result = AcceptPage::process( $post, $token );
		remove_filter( 'woocommerce_package_rates', '__return_empty_array' );
		$this->assertSame( 'perfquote_no_shipping', $result['code'], wp_json_encode( $result ) );
		$this->assertSame( 'This store does not ship to that address.', $result['error'] );
		$this->assertSame( 0, $this->orders() );
	}

	public function test_virtual_products_show_no_shipping_box() {
		list( , $token ) = $this->sent();
		$this->assertStringContainsString( 'ship_to_different_address', AcceptPage::render( $token ) );

		$id   = QuoteFixture::create( 1 );
		$repo = new Repository();
		$repo->update( $id, array( 'status' => 'sent' ) );
		$token   = ( new TokenService( $repo ) )->issue( $id );
		$product = wc_get_product( $this->ids['simple'] );
		$product->set_virtual( true );
		$product->save();
		$html = AcceptPage::render( $token );
		$product->set_virtual( false );
		$product->save();
		$this->assertStringContainsString( 'name="billing_country"', $html );
		$this->assertStringNotContainsString( 'ship_to_different_address', $html );
	}

	/**
	 * Run handle_post() and return the redirect it makes (it exits, so the redirect filter throws).
	 *
	 * @param array<string,string> $post Posted fields.
	 * @return array{0:string,1:int}
	 */
	private function handle( array $post ): array {
		$_POST = $post;
		add_filter(
			'wp_redirect',
			static function ( $location, $status ) {
				throw new \RuntimeException( wp_json_encode( array( $location, $status ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			},
			10,
			2
		);
		try {
			AcceptPage::handle_post();
		} catch ( \RuntimeException $e ) {
			$_POST = array();
			return json_decode( $e->getMessage(), true );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}
		$this->fail( 'No redirect.' );
	}

	public function test_handle_post_redirects_303_to_the_pay_url_on_success() {
		list( $id, $token ) = $this->sent();
		$post               = $this->post( $id, $token ) + array( 'perfquote' => $token );
		list( $url, $code ) = $this->handle( $post );
		$order              = wc_get_order( (int) ( new Repository() )->get( $id )['order_id'] );
		$this->assertSame( 303, $code );
		$this->assertSame( $order->get_checkout_payment_url(), $url );
	}

	public function test_handle_post_sends_a_bad_nonce_back_to_the_link_with_the_error_and_the_page_shows_it() {
		list( $id, $token )       = $this->sent();
		$post                     = $this->post( $id, $token ) + array( 'perfquote' => $token );
		$post['_perfquote_nonce'] = 'nope';
		list( $url, $code )       = $this->handle( $post );
		$this->assertSame( 303, $code );
		$this->assertSame( AcceptPage::url( $token ) . '&perfquote_error=perfquote_not_sent', $url );
		$this->assertSame( 0, $this->orders() );

		$_GET['perfquote_error'] = 'perfquote_not_sent';
		$this->assertStringContainsString( 'This quote is no longer available.', AcceptView::message( '' ) );
		$_GET['perfquote_error'] = 'invalid';
		$this->assertStringContainsString( 'Please check your address.', AcceptView::message( '' ) );
	}

	public function test_unknown_errors_get_the_f8_message() {
		$this->assertSame( 'We could not create your order, please try again or contact the store', AcceptView::text( 'perfquote_failed' ) );
	}
}
