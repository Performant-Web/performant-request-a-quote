<?php
/**
 * Lifecycle on a network: tables per site.
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use WP_UnitTestCase;

/**
 * Runs only in the multisite PHPUnit run.
 *
 * @group ms-required
 */
class LifecycleMultisiteTest extends WP_UnitTestCase {

	private function has_tables(): bool {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$has = false !== $wpdb->query( 'SELECT 1 FROM ' . Lifecycle::quotes_table() . ' LIMIT 0' ) // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL
			&& false !== $wpdb->query( 'SELECT 1 FROM ' . Lifecycle::lines_table() . ' LIMIT 0' ); // phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL
		$wpdb->suppress_errors( false );
		return $has;
	}

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: runs in the multisite PHPUnit step (bin/check --gate), skipped in the single-site run.' );
		}
	}

	public function test_network_activation_creates_nothing() {
		Lifecycle::activate( true );
		$this->assertFalse( wp_next_scheduled( 'perfquote_daily' ) );
		$this->assertFalse( Lifecycle::ready() );
	}

	public function test_new_site_gets_tables_and_deleted_site_loses_them() {
		$id = self::factory()->blog->create();
		switch_to_blog( $id );
		$this->assertTrue( $this->has_tables() );
		$this->assertTrue( Lifecycle::ready() );
		restore_current_blog();

		wp_delete_site( $id );
		$this->assertFalse( $this->has_tables_on( $id ) );
	}

	private function has_tables_on( int $id ): bool {
		switch_to_blog( $id );
		$has = $this->has_tables();
		restore_current_blog();
		return $has;
	}

	public function test_uninstall_follows_each_sites_keep_data() {
		$drop = self::factory()->blog->create();
		$keep = self::factory()->blog->create();
		switch_to_blog( $keep );
		update_option( 'perfquote_settings', array( 'keep_data' => true ) );
		restore_current_blog();

		Lifecycle::uninstall();

		$this->assertFalse( $this->has_tables_on( $drop ) );
		$this->assertTrue( $this->has_tables_on( $keep ) );
	}
}
