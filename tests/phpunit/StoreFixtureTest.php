<?php
/**
 * The quote lab's store fixture.
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WC_Shipping_Zone;
use WC_Shipping_Zones;
use WC_Tax;
use WP_UnitTestCase;

/**
 * Covers StoreFixture.
 */
class StoreFixtureTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
	}

	public function test_seed_twice_creates_one_product_per_sku() {
		$first  = StoreFixture::seed();
		$second = StoreFixture::seed();
		$this->assertSame( $first, $second );
		$this->assertSame( $first['simple'], wc_get_product_id_by_sku( 'perfquote-simple' ) );
		$this->assertSame( $first['variable'], wc_get_product_id_by_sku( 'perfquote-variable' ) );
		$this->assertSame( $first['out_of_stock'], wc_get_product_id_by_sku( 'perfquote-out-of-stock' ) );
		$this->assertCount( 2, wc_get_product( $first['variable'] )->get_children() );
	}

	public function test_products_have_the_prices_and_stock() {
		$ids    = StoreFixture::seed();
		$simple = wc_get_product( $ids['simple'] );
		$this->assertSame( '20.00', $simple->get_regular_price() );
		$this->assertSame( '15.00', $simple->get_sale_price() );
		$this->assertSame( 50, $simple->get_stock_quantity() );

		$s = wc_get_product( $ids['variations']['S'] );
		$m = wc_get_product( $ids['variations']['M'] );
		$this->assertSame( '30.00', $s->get_regular_price() );
		$this->assertSame( 10, $s->get_stock_quantity() );
		$this->assertSame( '35.00', $m->get_regular_price() );
		$this->assertSame( 2, $m->get_stock_quantity() );

		$out = wc_get_product( $ids['out_of_stock'] );
		$this->assertSame( '40.00', $out->get_regular_price() );
		$this->assertSame( 0, $out->get_stock_quantity() );
		$this->assertSame( 'no', $out->get_backorders() );
	}

	public function test_reset_stock_restores_the_quantities() {
		$ids = StoreFixture::seed();
		wc_update_product_stock( $ids['simple'], 3 );
		StoreFixture::reset_stock();
		$this->assertSame( 50, wc_get_product( $ids['simple'] )->get_stock_quantity() );
	}

	public function test_tax_rates_follow_the_address_country() {
		StoreFixture::tax( true );
		$this->assertSame( 'yes', get_option( 'woocommerce_calc_taxes' ) );
		$us = WC_Tax::find_rates( StoreFixture::address( 'us' ) );
		$de = WC_Tax::find_rates( StoreFixture::address( 'de' ) );
		$this->assertEquals( 10, reset( $us )['rate'] );
		$this->assertEquals( 19, reset( $de )['rate'] );
	}

	public function test_tax_off_and_prices_include_tax_switches() {
		StoreFixture::tax( false );
		$this->assertSame( 'no', get_option( 'woocommerce_calc_taxes' ) );
		$this->assertSame( 'no', get_option( 'woocommerce_prices_include_tax' ) );
		StoreFixture::tax( true, true );
		$this->assertSame( 'yes', get_option( 'woocommerce_prices_include_tax' ) );
	}

	public function test_shipping_zones_match_the_addresses() {
		StoreFixture::seed();
		$cases = array(
			'us' => array(
				'Fixture US',
				array( '10.00', '15.00' ),
			),
			'de' => array(
				'Fixture Germany',
				array( '25.00' ),
			),
		);
		foreach ( $cases as $which => $expected ) {
			$address = StoreFixture::address( $which );
			$zone    = WC_Shipping_Zones::get_zone_matching_package( array( 'destination' => $address ) );
			$this->assertSame( $expected[0], $zone->get_zone_name() );
			$costs = array();
			foreach ( $zone->get_shipping_methods() as $method ) {
				$this->assertSame( 'flat_rate', $method->id );
				$costs[] = $method->get_option( 'cost' );
			}
			$this->assertSame( $expected[1], $costs );
		}
	}

	public function test_seed_twice_keeps_one_tax_rate_per_country() {
		StoreFixture::seed();
		StoreFixture::tax( true );
		StoreFixture::seed();
		StoreFixture::tax( true );
		$this->assertCount( 1, WC_Tax::find_rates( array( 'country' => 'US' ) ) );
		$this->assertCount( 1, WC_Tax::find_rates( array( 'country' => 'DE' ) ) );

		// The table itself, not the API: a duplicate row would still be in it. Uncached on purpose, the test wants the live count.
		global $wpdb;
		$rows = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_name IN (%s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'Fixture tax US',
				'Fixture tax DE'
			)
		);
		$this->assertSame( 2, $rows );
	}

	public function test_seed_twice_keeps_one_zone_per_name_and_three_flat_rates() {
		StoreFixture::seed();
		StoreFixture::seed();
		$fixture_zones = array( 'Fixture US', 'Fixture Germany' );
		$names         = array();
		$costs         = array();
		$flat_rates    = 0;
		foreach ( WC_Shipping_Zones::get_zones() as $data ) {
			if ( ! in_array( $data['zone_name'], $fixture_zones, true ) ) {
				continue;
			}
			$names[] = $data['zone_name'];
			$zone    = new WC_Shipping_Zone( $data['zone_id'] );
			foreach ( $zone->get_shipping_methods() as $method ) {
				++$flat_rates;
				$costs[] = $method->get_option( 'cost' );
			}
		}
		sort( $names );
		$this->assertSame( array( 'Fixture Germany', 'Fixture US' ), $names );
		$this->assertSame( 3, $flat_rates );
		sort( $costs );
		$this->assertSame( array( '10.00', '15.00', '25.00' ), $costs );
	}
}
