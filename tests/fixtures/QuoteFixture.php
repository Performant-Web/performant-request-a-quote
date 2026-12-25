<?php
/**
 * The quote lab's quote: a quote with up to ten lines on the store fixture's products (SPEC §12).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests\Fixtures;

use Performant\RequestAQuote\Quote\Repository;
use RuntimeException;

/**
 * Creates quotes through the repository.
 */
class QuoteFixture {

	/**
	 * Create a quote with lines cycling through the simple product and the two variations (quantity 1 to 3).
	 *
	 * @param int                 $lines  Number of lines.
	 * @param string              $status Status after creation.
	 * @param array<string,mixed> $quote  Quote columns that replace the defaults.
	 * @return int Quote id.
	 * @throws RuntimeException When the quote cannot be stored.
	 */
	public static function create( int $lines = 10, string $status = 'new', array $quote = array() ): int {
		$repository = new Repository();
		$id         = $repository->create(
			$quote + array(
				'name'     => 'Fixture Shopper',
				'email'    => 'shopper@example.com',
				'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD',
			),
			self::lines( $lines )
		);
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( esc_html( $id->get_error_message() ) );
		}
		if ( 'new' !== $status ) {
			$repository->update( $id, array( 'status' => $status ) );
		}
		return $id;
	}

	/**
	 * The lines.
	 *
	 * @param int $count Number of lines.
	 * @return array<int,array<string,mixed>>
	 */
	private static function lines( int $count ): array {
		$products = self::products();
		$lines    = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$product = $products[ $i % count( $products ) ];
			$lines[] = $product + array( 'quantity' => 1 + $i % 3 );
		}
		return $lines;
	}

	/**
	 * The store fixture's simple product and two variations; made-up ids without WooCommerce.
	 *
	 * @return array<int,array{product_id:int,variation_id:int,name:string}>
	 */
	private static function products(): array {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return array(
				self::line( 101, 0, 'Quote fixture simple' ),
				self::line( 102, 103, 'Quote fixture variable - S' ),
				self::line( 102, 104, 'Quote fixture variable - M' ),
			);
		}
		$simple = wc_get_product_id_by_sku( StoreFixture::SKU_SIMPLE );
		if ( ! $simple ) {
			StoreFixture::seed();
		}
		$ids = array(
			array( wc_get_product_id_by_sku( StoreFixture::SKU_SIMPLE ), 0 ),
			array( wc_get_product_id_by_sku( StoreFixture::SKU_VARIABLE ), wc_get_product_id_by_sku( StoreFixture::SKU_VARIABLE . '-s' ) ),
			array( wc_get_product_id_by_sku( StoreFixture::SKU_VARIABLE ), wc_get_product_id_by_sku( StoreFixture::SKU_VARIABLE . '-m' ) ),
		);
		return array_map(
			static function ( array $pair ): array {
				$product = wc_get_product( $pair[1] ? $pair[1] : $pair[0] );
				return self::line( (int) $pair[0], (int) $pair[1], $product ? $product->get_name() : 'Quote fixture product' );
			},
			$ids
		);
	}

	/**
	 * One line's product columns.
	 *
	 * @param int    $product_id   Product id.
	 * @param int    $variation_id Variation id or 0.
	 * @param string $name         Name.
	 * @return array{product_id:int,variation_id:int,name:string}
	 */
	private static function line( int $product_id, int $variation_id, string $name ): array {
		return array(
			'product_id'   => $product_id,
			'variation_id' => $variation_id,
			'name'         => $name,
		);
	}
}
