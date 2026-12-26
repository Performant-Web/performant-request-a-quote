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

		$any    = array(
			'limit'  => -1,
			'return' => 'ids',
			'status' => 'any',
		);
		$before = count( wc_get_orders( $any ) );
		// WC_Order::save() swallows a throw from its own hooks, so throw where nothing catches it:
		// after the order is saved, while the note is added.
		$thrower = static function () {
			throw new RuntimeException( 'boom from a hook' );
		};
		add_action( 'woocommerce_order_note_added', $thrower );
		$address = StoreFixture::address( 'us' );
		$result  = ( new Converter( $repo ) )->convert( $id, $address, $address );
		remove_action( 'woocommerce_order_note_added', $thrower );

		$this->assertWPError( $result );
		$ours = wc_get_orders( $any + array( 'created_via' => 'perfquote' ) );
		$this->assertSame( array(), $ours );
		$this->assertSame( $before, count( wc_get_orders( $any ) ) );
		$quote = $repo->get( $id );
		$this->assertSame( 'sent', $quote['status'] );
		$this->assertStringContainsString( 'boom from a hook', (string) $quote['last_error'] );
	}
}
