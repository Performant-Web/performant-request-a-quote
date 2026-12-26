<?php
/**
 * The quote lab's quote: a quote with up to ten lines on the store fixture's products (SPEC §12).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests\Fixtures;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use RuntimeException;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test setup; table names are ours.

/**
 * Creates quotes through the repository, or in bulk for the large-data tests.
 */
class QuoteFixture {

	/** Rows per multi-row INSERT in bulk(). */
	const BULK_BATCH = 500;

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
	 * Insert quotes straight into the tables, for the large-data tests: one line each, statuses cycled over the
	 * seven, created dates spread over two years from a fixed base (deterministic). Repository::create() is not
	 * used: it checks the row cap for every quote.
	 *
	 * @param int $count Number of quotes.
	 */
	public static function bulk( int $count ): void {
		$products = self::products();
		for ( $from = 0; $from < $count; $from += self::BULK_BATCH ) {
			self::bulk_batch( $from, min( $count, $from + self::BULK_BATCH ), $count, $products );
		}
	}

	/**
	 * One multi-row INSERT of quotes and one of their lines.
	 *
	 * @param int   $from     First quote index.
	 * @param int   $to       Index after the last.
	 * @param int   $count    Total quotes being made (spreads the dates).
	 * @param array $products Products to cycle through: product_id, variation_id, name.
	 */
	private static function bulk_batch( int $from, int $to, int $count, array $products ): void {
		global $wpdb;
		$quotes       = array();
		$base         = strtotime( '2024-01-01 00:00:00 UTC' );
		$span         = 2 * YEAR_IN_SECONDS;
		$quotes_table = Lifecycle::quotes_table();
		$statuses     = Repository::STATUSES;
		for ( $i = $from; $i < $to; $i++ ) {
			$created  = gmdate( 'Y-m-d H:i:s', $base + (int) ( $i * $span / $count ) );
			$quotes[] = $wpdb->prepare( '(%s,%s,%s,%s,%s,%s)', $statuses[ $i % count( $statuses ) ], "Bulk Shopper {$i}", "bulk{$i}@example.com", $created, $created, 'USD' );
		}
		$wpdb->query( "INSERT INTO {$quotes_table} (status,name,email,created_gmt,updated_gmt,currency) VALUES " . implode( ',', $quotes ) );
		// The batch is the newest rows, so the last $to - $from ids, in ascending order, match the indexes.
		$ids   = array_reverse( array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$quotes_table} ORDER BY id DESC LIMIT %d", $to - $from ) ) ) );
		$lines = array();
		foreach ( $ids as $offset => $quote_id ) {
			$product = $products[ ( $from + $offset ) % count( $products ) ];
			$lines[] = $wpdb->prepare( '(%d,%d,%d,%d,%s,%s)', $quote_id, $product['product_id'], $product['variation_id'], 1 + ( $from + $offset ) % 3, $product['name'], '10.00' );
		}
		$wpdb->query( 'INSERT INTO ' . Lifecycle::lines_table() . ' (quote_id,product_id,variation_id,quantity,name,unit_price) VALUES ' . implode( ',', $lines ) );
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
