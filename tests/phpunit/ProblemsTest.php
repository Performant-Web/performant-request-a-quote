<?php
/**
 * Admin\Problems: the detected problems, their cause and fix (SPEC §9, §14).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Admin\Problems;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test setup on our own tables.
/**
 * Problems: what the Quotes screen reports, and when a report clears.
 */
class ProblemsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		global $wpdb;
		Lifecycle::install();
		$wpdb->query( 'DELETE FROM ' . Lifecycle::lines_table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::quotes_table() );
		delete_option( 'perfquote_state' );
	}

	private function quote( string $name ): array {
		return array(
			'name'     => $name,
			'email'    => strtolower( $name ) . '@example.com',
			'currency' => 'USD',
		);
	}

	private function keys(): array {
		return array_column( Problems::detected(), 'key' );
	}

	public function test_with_no_state_there_are_no_problems() {
		$this->assertSame( array(), Problems::detected() );
	}

	public function test_a_database_error_is_one_item_with_its_cause_and_fix() {
		Lifecycle::set_state( 'db_error', 'Disk full' );
		$items = Problems::detected();
		$this->assertSame( array( 'db_error' ), array_column( $items, 'key' ) );
		$this->assertStringContainsString( 'Disk full', $items[0]['cause'] );
		$this->assertStringContainsString( 'Deactivate and activate the plugin', $items[0]['fix'] );
		$this->assertSame( '', $items[0]['guide'] );
	}

	public function test_missing_tables_are_reported_when_no_database_error_is_stored() {
		update_option( 'perfquote_db_version', 0 );
		$this->assertSame( array( 'tables_missing' ), $this->keys() );
	}

	public function test_a_database_error_replaces_the_missing_tables_item() {
		update_option( 'perfquote_db_version', 0 );
		Lifecycle::set_state( 'db_error', 'Disk full' );
		$this->assertSame( array( 'db_error' ), $this->keys() );
	}

	public function test_a_refused_request_at_the_cap_is_reported_until_the_store_is_below_it() {
		$capped = new Repository( 2 );
		$first  = $capped->create( $this->quote( 'A' ), array() );
		$capped->create( $this->quote( 'B' ), array() );

		$refused = $capped->create( $this->quote( 'C' ), array() );
		$this->assertTrue( is_wp_error( $refused ) );

		Problems::record_full();
		$this->assertSame( array( 'full' ), array_column( Problems::detected( 2 ), 'key' ) );
		$this->assertStringContainsString( '20,000', Problems::detected( 2 )[0]['cause'] );

		$capped->delete( array( $first ) );
		$this->assertSame( array(), Problems::detected( 2 ) );
		$this->assertArrayNotHasKey( 'full_since', Lifecycle::state() );
	}

	public function test_record_full_keeps_the_first_time() {
		Problems::record_full();
		$first = Lifecycle::state()['full_since'];
		Problems::record_full();
		$this->assertSame( $first, Lifecycle::state()['full_since'] );
	}
}
