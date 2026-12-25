<?php
/**
 * Must never 3: quotes are never stored in the posts table (SPEC §7, §12).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WP_UnitTestCase;

/**
 * Creating, updating and deleting quotes adds no row to the posts or postmeta tables.
 */
class NoPostsWriteTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		if ( class_exists( 'WooCommerce' ) ) {
			StoreFixture::seed(); // Products are posts: make them before counting.
		}
	}

	/**
	 * HPOS on and off.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function hpos(): array {
		return array(
			'hpos on'  => array( 'yes' ),
			'hpos off' => array( 'no' ),
		);
	}

	/**
	 * Rows in the posts and postmeta tables.
	 *
	 * @return array{posts:int,postmeta:int}
	 */
	private function counts(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		return array(
			'posts'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ),
			'postmeta' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta}" ),
		);
		// phpcs:enable
	}

	/**
	 * Create, update and delete the 10-line fixture quote.
	 *
	 * @dataProvider hpos
	 *
	 * @param string $hpos The HPOS setting.
	 */
	public function test_quotes_never_touch_the_posts_table( string $hpos ) {
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$repository = new Repository();
		$before     = $this->counts();

		$id    = QuoteFixture::create();
		$lines = $repository->lines( $id );
		$this->assertCount( 10, $lines );
		$repository->update( $id, array( 'store_note' => 'Prices inside' ) );
		$repository->update_lines( $id, array( $lines[0]['id'] => array( 'unit_price' => '9.99' ) ) );
		$this->assertTrue( $repository->compare_and_set_status( $id, 'new', 'sent' ) );
		$this->assertSame( 1, $repository->delete( array( $id ) ) );

		$this->assertSame( $before, $this->counts() );
	}
}
