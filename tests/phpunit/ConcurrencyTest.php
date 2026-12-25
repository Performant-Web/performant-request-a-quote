<?php
/**
 * Two accepts give one order (SPEC §12, F5).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Order\Converter;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WP_UnitTestCase;

/**
 * The lock in Converter.
 */
class ConcurrencyTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		Lifecycle::install();
		StoreFixture::seed();
		StoreFixture::reset_stock();
	}

	public function test_second_convert_after_the_lock_makes_no_second_order() {
		$repo = new Repository();
		$id   = QuoteFixture::create( 1, 'sent' );
		$repo->update( $id, array( 'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
		$lines = $repo->lines( $id );
		$repo->update_lines( $id, array( $lines[0]['id'] => array( 'unit_price' => '10.00' ) ) );

		$address = StoreFixture::address( 'us' );
		$second  = null;
		// Start the second request when the first has won the lock but built nothing yet.
		add_action(
			'woocommerce_new_order',
			function () use ( $id, $address, &$second ) {
				if ( null === $second ) {
					$second = ( new Converter( new Repository() ) )->convert( $id, $address, $address );
				}
			}
		);
		$first = ( new Converter( $repo ) )->convert( $id, $address, $address );

		$this->assertNotWPError( $first );
		$this->assertWPError( $second );
		$this->assertSame( 'perfquote_in_progress', $second->get_error_code() );
		$this->assertCount( 1, wc_get_orders( array( 'meta_key' => '_perfquote_quote_id' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$third = ( new Converter( $repo ) )->convert( $id, $address, $address );
		$this->assertSame( $first->get_id(), $third->get_id() );
	}
}
