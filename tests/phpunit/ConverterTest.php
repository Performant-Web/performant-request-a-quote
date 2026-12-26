<?php
/**
 * Order\Converter: a Sent quote becomes one pending order (SPEC §9, F5).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Order\Converter;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WC_Order;
use WP_UnitTestCase;

/**
 * Covers Converter.
 */
class ConverterTest extends WP_UnitTestCase {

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
	}

	/**
	 * A Sent quote with prices.
	 *
	 * @param int                 $lines Lines.
	 * @param array<string,mixed> $quote Columns.
	 */
	private function sent( int $lines = 3, array $quote = array() ): int {
		$id   = QuoteFixture::create( $lines, 'new', $quote );
		$repo = new Repository();
		foreach ( $repo->lines( $id ) as $line ) {
			$repo->update_lines( $id, array( $line['id'] => array( 'unit_price' => '12.50' ) ) );
		}
		$repo->update(
			$id,
			array(
				'status'      => 'sent',
				'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		return $id;
	}

	/**
	 * Run the converter.
	 *
	 * @param int    $id    Quote id.
	 * @param string $where 'us' or 'de'.
	 * @return WC_Order|\WP_Error
	 */
	private function convert( int $id, string $where = 'us' ) {
		$address = StoreFixture::address( $where );
		return ( new Converter( new Repository() ) )->convert( $id, $address, $address );
	}

	public function test_three_lines_become_one_pending_order_at_quoted_prices() {
		$id    = $this->sent();
		$fired = 0;
		add_action(
			'perfquote_order_created',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		$order = $this->convert( $id );
		$this->assertInstanceOf( WC_Order::class, $order, is_wp_error( $order ) ? $order->get_error_message() : '' );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertCount( 3, $order->get_items() );
		// Quantities 1, 2, 3 at 12.50.
		$this->assertEquals( 75.0, $order->get_total() - (float) $order->get_shipping_total() );
		$quote = ( new Repository() )->get( $id );
		$this->assertSame( 'accepted', $quote['status'] );
		$this->assertSame( $order->get_id(), $quote['order_id'] );
		$this->assertSame( (string) $id, (string) $order->get_meta( '_perfquote_quote_id' ) );
		$this->assertNotEmpty( $order->get_meta( '_perfquote_expires' ) );
		$this->assertSame( 1, $fired );
	}

	public function test_line_totals_ignore_a_sale_price_and_a_coupon() {
		// StoreFixture::seed() sets neither, so both are added here.
		$product = wc_get_product( $this->ids['simple'] );
		$product->set_sale_price( '1.00' );
		$product->save();
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'TEN' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
		$order = $this->convert( $this->sent() );
		$this->assertInstanceOf( WC_Order::class, $order );
		foreach ( $order->get_items() as $item ) {
			$expected = $item->get_quantity() * 12.5;
			$this->assertEquals( $expected, (float) $item->get_subtotal() );
			$this->assertEquals( $expected, (float) $item->get_total() );
		}
	}

	public function test_tax_follows_the_address() {
		StoreFixture::tax( true );
		$us = $this->convert( $this->sent() );
		$de = $this->convert( $this->sent(), 'de' );
		$this->assertEquals( 7.5, round( $us->get_total_tax() - (float) $us->get_shipping_tax(), 2 ) );
		// WooCommerce rounds each line: 2.38 + 4.75 + 7.13.
		$this->assertEquals( 14.26, round( $de->get_total_tax() - (float) $de->get_shipping_tax(), 2 ) );
	}

	public function test_prices_include_tax_converts_the_line_total() {
		StoreFixture::tax( true, true );
		$order = $this->convert( $this->sent( 1, array( 'prices_include_tax' => 1 ) ) );
		$items = array_values( $order->get_items() );
		$line  = $items[0];
		$this->assertEquals( round( 12.5 / 1.1, 2 ), round( (float) $line->get_total(), 2 ) );
	}

	public function test_fixed_shipping_amount_is_one_line() {
		$order = $this->convert( $this->sent( 3, array( 'shipping_amount' => '7.00' ) ) );
		$this->assertCount( 1, $order->get_items( 'shipping' ) );
		$this->assertEquals( 7.0, $order->get_shipping_total() );
	}

	public function test_cheapest_rate_is_used_and_no_zone_refuses() {
		$order = $this->convert( $this->sent() );
		$this->assertEquals( 10.0, $order->get_shipping_total() );

		$id = $this->sent();
		$ad = array( 'country' => 'FR' ) + StoreFixture::address( 'us' );
		$e  = ( new Converter( new Repository() ) )->convert( $id, $ad, $ad );
		$this->assertWPError( $e );
		$this->assertSame( 'perfquote_no_shipping', $e->get_error_code() );
		$this->assertSame( 'sent', ( new Repository() )->get( $id )['status'] );
	}

	public function test_refusals_leave_the_quote_sent() {
		$repo = new Repository();

		$expired = $this->sent();
		$repo->update( $expired, array( 'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );
		$this->assertSame( 'perfquote_expired', $this->convert( $expired )->get_error_code() );

		$new = QuoteFixture::create( 3 );
		$this->assertSame( 'perfquote_not_sent', $this->convert( $new )->get_error_code() );

		$currency = $this->sent( 3, array( 'currency' => 'EUR' ) );
		$this->assertSame( 'perfquote_currency', $this->convert( $currency )->get_error_code() );

		$gone = $this->sent();
		wp_delete_post( $this->ids['simple'], true );
		$this->assertSame( 'perfquote_unavailable', $this->convert( $gone )->get_error_code() );
		$this->assertSame( 'sent', $repo->get( $gone )['status'] );
		$this->assertSame( 'sent', $repo->get( $expired )['status'] );
	}

	public function test_short_variation_is_named() {
		wc_update_product_stock( $this->ids['variations']['M'], 2 );
		$id = $this->sent( 3 ); // Lines: simple x1, S x2, M x3 (stock 2).
		$e  = $this->convert( $id );
		$this->assertSame( 'perfquote_short', $e->get_error_code() );
		$this->assertCount( 1, $e->get_error_data() );
		$this->assertSame( 'sent', ( new Repository() )->get( $id )['status'] );
	}

	public function test_ten_lines_stay_within_the_query_budget() {
		global $wpdb;
		$id = $this->sent( 10, array( 'shipping_amount' => '5.00' ) );
		wc_update_product_stock( $this->ids['variations']['S'], 100 );
		$before = $wpdb->num_queries;
		$order  = $this->convert( $id );
		$this->assertInstanceOf( WC_Order::class, $order );
		$queries = $wpdb->num_queries - $before;
		fwrite( STDERR, "\nConverting a 10-line quote: {$queries} queries\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		// SPEC §10: measured 545, budget 550. Most are WooCommerce's order and item-meta writes.
		$this->assertLessThanOrEqual( 550, $queries );
	}
}
