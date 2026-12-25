<?php
/**
 * The quote lab's store: three products, tax on and off, two shipping zones, two addresses (SPEC §12).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests\Fixtures;

use PHPUnit\Framework\TestCase;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WC_Shipping_Zone;
use WC_Shipping_Zones;
use WC_Tax;

/**
 * Seeds a WooCommerce store the component tests run on. Every method is safe to call twice.
 */
class StoreFixture {

	const SKU_SIMPLE       = 'perfquote-simple';
	const SKU_VARIABLE     = 'perfquote-variable';
	const SKU_OUT_OF_STOCK = 'perfquote-out-of-stock';

	/**
	 * Skips the test when WooCommerce is not active.
	 *
	 * @param TestCase $test The running test.
	 */
	public static function require_woocommerce( TestCase $test ): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$test::markTestSkipped( 'WooCommerce is not active.' );
		}
	}

	/**
	 * Creates what is missing: store settings, products, tax rates and shipping zones.
	 *
	 * @return array{simple:int,variable:int,variations:array{S:int,M:int},out_of_stock:int}
	 */
	public static function seed(): array {
		self::store_settings();
		self::tax_rates();
		self::shipping_zones();

		$simple   = self::simple_product();
		$variable = self::variable_product();
		$out      = self::out_of_stock_product();

		return array(
			'simple'       => $simple,
			'variable'     => $variable['id'],
			'variations'   => $variable['variations'],
			'out_of_stock' => $out,
		);
	}

	/**
	 * Turns tax on or off and sets whether prices are entered with tax.
	 *
	 * @param bool $on                 Whether taxes are calculated.
	 * @param bool $prices_include_tax Whether prices are entered including tax.
	 */
	public static function tax( bool $on, bool $prices_include_tax = false ): void {
		self::tax_rates();
		update_option( 'woocommerce_calc_taxes', $on ? 'yes' : 'no' );
		update_option( 'woocommerce_prices_include_tax', $prices_include_tax ? 'yes' : 'no' );
	}

	/**
	 * A WooCommerce billing/shipping address.
	 *
	 * @param string $which 'us' or 'de'.
	 * @return array<string,string>
	 */
	public static function address( string $which ): array {
		$common = array(
			'first_name' => 'Ada',
			'last_name'  => 'Buyer',
			'company'    => '',
			'address_2'  => '',
			'email'      => 'buyer@example.com',
			'phone'      => '5550100',
		);
		if ( 'de' === $which ) {
			return $common + array(
				'address_1' => 'Torstrasse 1',
				'city'      => 'Berlin',
				'state'     => '',
				'postcode'  => '10115',
				'country'   => 'DE',
			);
		}
		return $common + array(
			'address_1' => '1 Market Street',
			'city'      => 'San Francisco',
			'state'     => 'CA',
			'postcode'  => '94103',
			'country'   => 'US',
		);
	}

	/**
	 * Puts every product's stock back to what seed() sets.
	 */
	public static function reset_stock(): void {
		$ids = self::seed();
		self::set_stock( $ids['simple'], 50 );
		self::set_stock( $ids['variations']['S'], 10 );
		self::set_stock( $ids['variations']['M'], 2 );
		self::set_stock( $ids['out_of_stock'], 0 );
	}

	/**
	 * Base country and where the store sells and ships.
	 */
	private static function store_settings(): void {
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US', 'DE' ) );
		update_option( 'woocommerce_ship_to_countries', '' );
		update_option( 'woocommerce_currency', 'USD' );
	}

	/**
	 * Inserts the US 10% and DE 19% standard rates once.
	 */
	private static function tax_rates(): void {
		$rates = array(
			'US' => '10.0000',
			'DE' => '19.0000',
		);
		foreach ( $rates as $country => $rate ) {
			if ( WC_Tax::find_rates( array( 'country' => $country ) ) ) {
				continue;
			}
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => $country,
					'tax_rate'          => $rate,
					'tax_rate_name'     => 'Fixture tax ' . $country,
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate_order'    => 1,
					'tax_rate_class'    => '',
				)
			);
		}
	}

	/**
	 * Creates the two shipping zones and their flat rates once.
	 */
	private static function shipping_zones(): void {
		self::zone(
			'Fixture US',
			'US',
			array(
				'Standard' => '10.00',
				'Express'  => '15.00',
			)
		);
		self::zone( 'Fixture Germany', 'DE', array( 'Standard' => '25.00' ) );
	}

	/**
	 * Creates one zone with flat-rate methods unless a zone of that name exists.
	 *
	 * @param string               $name    Zone name.
	 * @param string               $country Country code.
	 * @param array<string,string> $rates   Method title => cost.
	 */
	private static function zone( string $name, string $country, array $rates ): void {
		foreach ( WC_Shipping_Zones::get_zones() as $existing ) {
			if ( $name === $existing['zone_name'] ) {
				return;
			}
		}
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( $name );
		$zone->add_location( $country, 'country' );
		$zone->save();
		foreach ( $rates as $title => $cost ) {
			$instance_id = $zone->add_shipping_method( 'flat_rate' );
			update_option(
				'woocommerce_flat_rate_' . $instance_id . '_settings',
				array(
					'title'      => $title,
					'tax_status' => 'taxable',
					'cost'       => $cost,
				)
			);
		}
	}

	/**
	 * Finds a product by SKU or returns a new one of the class.
	 *
	 * @param string $sku   SKU.
	 * @param string $type  Product class when none exists.
	 * @return WC_Product
	 */
	private static function find_or_new( string $sku, string $type ): WC_Product {
		$id = wc_get_product_id_by_sku( $sku );
		return $id ? wc_get_product( $id ) : new $type();
	}

	/**
	 * The simple product with a sale price.
	 *
	 * @return int
	 */
	private static function simple_product(): int {
		$product = self::find_or_new( self::SKU_SIMPLE, WC_Product_Simple::class );
		$product->set_name( 'Quote fixture simple' );
		$product->set_sku( self::SKU_SIMPLE );
		$product->set_regular_price( '20.00' );
		$product->set_sale_price( '15.00' );
		$product->set_tax_status( 'taxable' );
		self::stock( $product, 50 );
		return $product->save();
	}

	/**
	 * The variable product with sizes S and M.
	 *
	 * @return array{id:int,variations:array{S:int,M:int}}
	 */
	private static function variable_product(): array {
		$product   = self::find_or_new( self::SKU_VARIABLE, WC_Product_Variable::class );
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$product->set_name( 'Quote fixture variable' );
		$product->set_sku( self::SKU_VARIABLE );
		$product->set_tax_status( 'taxable' );
		$product->set_attributes( array( $attribute ) );
		$id = $product->save();

		$variations = array();
		$specs      = array(
			'S' => array( '30.00', 10 ),
			'M' => array( '35.00', 2 ),
		);
		foreach ( $specs as $size => $data ) {
			$variations[ $size ] = self::variation( $id, $size, $data[0], $data[1] );
		}
		return array(
			'id'         => $id,
			'variations' => $variations,
		);
	}

	/**
	 * One variation of the variable product, found by its size.
	 *
	 * @param int    $parent_id Parent id.
	 * @param string $size   S or M.
	 * @param string $price  Regular price.
	 * @param int    $stock  Stock quantity.
	 * @return int
	 */
	private static function variation( int $parent_id, string $size, string $price, int $stock ): int {
		$sku       = self::SKU_VARIABLE . '-' . strtolower( $size );
		$id        = wc_get_product_id_by_sku( $sku );
		$variation = $id ? wc_get_product( $id ) : new WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->set_sku( $sku );
		$variation->set_attributes( array( 'size' => $size ) );
		$variation->set_regular_price( $price );
		$variation->set_tax_status( 'taxable' );
		self::stock( $variation, $stock );
		return $variation->save();
	}

	/**
	 * The product with no stock and no backorders.
	 *
	 * @return int
	 */
	private static function out_of_stock_product(): int {
		$product = self::find_or_new( self::SKU_OUT_OF_STOCK, WC_Product_Simple::class );
		$product->set_name( 'Quote fixture out of stock' );
		$product->set_sku( self::SKU_OUT_OF_STOCK );
		$product->set_regular_price( '40.00' );
		$product->set_backorders( 'no' );
		self::stock( $product, 0 );
		return $product->save();
	}

	/**
	 * Manages stock on a product, in memory.
	 *
	 * @param WC_Product $product  The product.
	 * @param int        $quantity Stock quantity.
	 */
	private static function stock( WC_Product $product, int $quantity ): void {
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $quantity );
		$product->set_stock_status( $quantity > 0 ? 'instock' : 'outofstock' );
	}

	/**
	 * Saves a stock quantity on a stored product.
	 *
	 * @param int $id       Product id.
	 * @param int $quantity Stock quantity.
	 */
	private static function set_stock( int $id, int $quantity ): void {
		$product = wc_get_product( $id );
		self::stock( $product, $quantity );
		$product->save();
	}
}
