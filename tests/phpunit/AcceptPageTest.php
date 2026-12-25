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

	public function test_unknown_errors_get_the_f8_message() {
		$this->assertSame( 'We could not create your order, please try again or contact the store', AcceptView::text( 'perfquote_failed' ) );
	}
}
