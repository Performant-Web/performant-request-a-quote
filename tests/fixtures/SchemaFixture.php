<?php
/**
 * Puts the quotes table back to an older schema for migration tests.
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests\Fixtures;

use Performant\RequestAQuote\Lifecycle;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test setup on our own tables.

/**
 * Rebuilds the tables instead of ALTER TABLE: in the test suite our tables are temporary, and DROP or CREATE of a
 * temporary table does not commit the test's transaction, while ALTER TABLE would (and leak the test's rows).
 */
class SchemaFixture {

	/**
	 * Empty v0.1 tables (no reminded column) at schema version 1, no stored error.
	 */
	public static function to_v01(): void {
		$strip = static function ( $query ) {
			return preg_replace( '/^\s*reminded DATETIME NULL,\n/m', '', $query );
		};
		self::drop();
		add_filter( 'query', $strip );
		Lifecycle::install();
		remove_filter( 'query', $strip );
		update_option( 'perfquote_db_version', 1, true );
		Lifecycle::set_state( 'db_error', null );
	}

	/**
	 * Empty current tables.
	 */
	public static function to_current(): void {
		self::drop();
		Lifecycle::set_state( 'db_error', null );
		Lifecycle::install();
	}

	/**
	 * Drop both tables of the current site.
	 */
	private static function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::quotes_table() . ', ' . Lifecycle::lines_table() );
	}
}
