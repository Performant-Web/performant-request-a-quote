<?php
/**
 * A throw leaves no half-built order (SPEC §12, F8).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Order\Converter;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Rollback in Converter.
 */
class FailureTest extends WP_UnitTestCase {

	public function test_a_throwing_hook_leaves_no_order_and_the_quote_sent() {
		StoreFixture::require_woocommerce( $this );
		Lifecycle::install();
		StoreFixture::seed();
		StoreFixture::reset_stock();
		$repo = new Repository();
		$id   = QuoteFixture::create( 1, 'sent' );
		$repo->update( $id, array( 'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
		$lines = $repo->lines( $id );
		$repo->update_lines( $id, array( $lines[0]['id'] => array( 'unit_price' => '10.00' ) ) );

		$calls   = 0;
		$thrower = static function () use ( &$calls ) {
			// The first save creates the order; throw on the next, with the order half built.
			if ( ++$calls > 1 ) {
				throw new RuntimeException( 'boom from a hook' );
			}
		};
		add_action( 'woocommerce_before_order_object_save', $thrower );
		$address = StoreFixture::address( 'us' );
		$result  = ( new Converter( $repo ) )->convert( $id, $address, $address );
		remove_action( 'woocommerce_before_order_object_save', $thrower );

		$this->assertWPError( $result );
		$this->assertSame( array(), wc_get_orders( array( 'meta_key' => '_perfquote_quote_id' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$quote = $repo->get( $id );
		$this->assertSame( 'sent', $quote['status'] );
		$this->assertNotSame( '', (string) $quote['last_error'] );
	}
}
