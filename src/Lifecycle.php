<?php
/**
 * Install, upgrade, deactivate and uninstall (SPEC §14).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote;

/**
 * Owns both tables per site, the schema version, the daily event and the cleanup on uninstall.
 */
final class Lifecycle {

	const DB_VERSION   = 2;
	const BASE_VERSION = 1; // The v0.1 tables: everything but reminders runs on them (SPEC §14).
	const EVENT        = 'perfquote_daily';

	/**
	 * Hook the requests that need no activation: admin requests and multisite site changes.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_install' ) );
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ), 20 );
		add_action( 'wp_uninitialize_site', array( self::class, 'uninitialize_site' ) );
	}

	/**
	 * The quotes table of the current site.
	 */
	public static function quotes_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfquote_quotes';
	}

	/**
	 * The quote lines table of the current site.
	 */
	public static function lines_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfquote_lines';
	}

	/**
	 * Whether the tables exist (v0.1 or later). Reads an autoloaded option: no query. A site that has not migrated
	 * yet, or whose migration failed, keeps working with reminders off (SPEC §14).
	 */
	public static function ready(): bool {
		return self::version() >= self::BASE_VERSION;
	}

	/**
	 * Whether the quotes table has the v0.2 reminded column. No query.
	 */
	public static function reminders_ready(): bool {
		return self::version() >= 2;
	}

	/**
	 * The stored schema version.
	 */
	private static function version(): int {
		return (int) get_option( 'perfquote_db_version', 0 );
	}

	/**
	 * The state option (autoload off).
	 *
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		$state = get_option( 'perfquote_state', array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Set one state key; null removes it.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public static function set_state( string $key, $value ): void {
		$state = self::state();
		if ( null === $value ) {
			unset( $state[ $key ] );
		} else {
			$state[ $key ] = $value;
		}
		update_option( 'perfquote_state', $state, false );
	}

	/**
	 * Create or migrate both tables on the current site. Returns '' or the error; on failure the old
	 * version keeps running and the error is stored for our screen (SPEC §14).
	 */
	public static function install(): string {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$suppressed = $wpdb->suppress_errors( true );
		dbDelta( self::schema() );
		$error = (string) $wpdb->last_error;
		foreach ( array( self::quotes_table(), self::lines_table() ) as $table ) {
			if ( ! self::table_exists( $table ) ) {
				$error = $error ? $error : sprintf( 'The table %s was not created.', $table );
				break;
			}
		}
		if ( ! $error && ! self::has_column( self::quotes_table(), 'reminded' ) ) {
			$error = sprintf( 'The column reminded was not added to %s.', self::quotes_table() );
		}
		$wpdb->suppress_errors( $suppressed );

		if ( $error ) {
			self::set_state( 'db_error', $error );
			return $error;
		}
		update_option( 'perfquote_db_version', self::DB_VERSION, true );
		self::set_state( 'db_error', null );
		return '';
	}

	/**
	 * On an admin request, install or migrate when the schema is old and no earlier attempt failed.
	 */
	public static function maybe_install(): void {
		if ( self::version() >= self::DB_VERSION || ! empty( self::state()['db_error'] ) ) {
			return;
		}
		self::activate_site();
	}

	/**
	 * Plugin activation. Network activation creates nothing: each site gets its tables on its first admin request.
	 *
	 * @param bool $network_wide Whether activated for the whole network.
	 */
	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			return;
		}
		self::activate_site();
	}

	/**
	 * The activation steps for the current site.
	 */
	public static function activate_site(): void {
		self::install();
		// A missing option costs a query on every request that reads a setting (the product pages, and the admin for
		// the privacy text), as WordPress does not remember a miss. Created once, autoloaded, kept if it exists.
		add_option( Settings::KEY, array(), '', Settings::AUTOLOAD );
		if ( ! wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::EVENT );
		}
	}

	/**
	 * Plugin deactivation: stop the event, keep all data.
	 *
	 * @param bool $network_wide Whether deactivated for the whole network.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			self::for_each_site( array( self::class, 'clear_event' ) );
			return;
		}
		self::clear_event();
	}

	/**
	 * Remove the daily event on the current site.
	 */
	public static function clear_event(): void {
		wp_clear_scheduled_hook( self::EVENT );
	}

	/**
	 * A new site gets the tables.
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function initialize_site( $site ): void {
		switch_to_blog( (int) $site->blog_id );
		self::activate_site();
		restore_current_blog();
	}

	/**
	 * A deleted site loses the tables.
	 *
	 * @param \WP_Site $site The site being deleted.
	 */
	public static function uninitialize_site( $site ): void {
		switch_to_blog( (int) $site->blog_id );
		self::drop_tables();
		restore_current_blog();
	}

	/**
	 * Uninstall every site (the whole network on multisite).
	 */
	public static function uninstall(): void {
		if ( is_multisite() ) {
			self::for_each_site( array( self::class, 'uninstall_site' ) );
			return;
		}
		self::uninstall_site();
	}

	/**
	 * Uninstall the current site. Keep data removes nothing; orders and their meta are never touched.
	 */
	public static function uninstall_site(): void {
		global $wpdb;
		self::clear_event();
		$settings = get_option( 'perfquote_settings', array() );
		if ( is_array( $settings ) && ! empty( $settings['keep_data'] ) ) {
			return;
		}
		self::drop_tables();
		delete_option( 'perfquote_settings' );
		delete_option( 'perfquote_db_version' );
		delete_option( 'perfquote_state' );
		delete_metadata( 'post', 0, '_perfquote_only', '', true );
		delete_metadata( 'term', 0, '_perfquote_only', '', true );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing our own transients.
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name.
				$wpdb->esc_like( '_transient_perfquote_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_perfquote_' ) . '%'
			)
		);
		wp_cache_flush(); // The rows went around the options cache.
	}

	/**
	 * Run a callback on every site, 100 at a time.
	 *
	 * @param callable $callback Called with no arguments, switched to the site.
	 */
	private static function for_each_site( callable $callback ): void {
		$offset = 0;
		$more   = true;
		do {
			$ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 100,
					'offset' => $offset,
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				call_user_func( $callback );
				restore_current_blog();
			}
			$offset += 100;
			$more    = 100 === count( $ids );
		} while ( $more );
	}

	/**
	 * Drop both tables of the current site.
	 */
	private static function drop_tables(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Our own tables.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( self::quotes_table() ) );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( self::lines_table() ) );
		// phpcs:enable
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		// A zero-row select, not SHOW TABLES: the latter does not list the temporary tables of the test suite.
		return false !== $wpdb->query( 'SELECT 1 FROM ' . esc_sql( $table ) . ' LIMIT 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table name.
	}

	/**
	 * Whether a table has a column.
	 *
	 * @param string $table  Full table name.
	 * @param string $column Column name.
	 */
	private static function has_column( string $table, string $column ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . esc_sql( $table ) . ' LIKE %s', $column ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table name.
	}

	/**
	 * The CREATE TABLE statements (SPEC §9).
	 */
	private static function schema(): string {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$quotes  = self::quotes_table();
		$lines   = self::lines_table();

		return "CREATE TABLE {$quotes} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  status VARCHAR(20) NOT NULL DEFAULT 'new',
  name VARCHAR(200) NOT NULL,
  email VARCHAR(100) NOT NULL,
  note TEXT NULL,
  created_gmt DATETIME NOT NULL,
  updated_gmt DATETIME NOT NULL,
  sent_gmt DATETIME NULL,
  expires_gmt DATETIME NULL,
  token_hash CHAR(64) NULL,
  order_id BIGINT UNSIGNED NULL,
  currency CHAR(3) NOT NULL,
  prices_include_tax TINYINT(1) NOT NULL DEFAULT 0,
  shipping_amount DECIMAL(19,4) NULL,
  store_note TEXT NULL,
  last_error TEXT NULL,
  reminded DATETIME NULL,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY email (email),
  KEY expires_gmt (expires_gmt),
  UNIQUE KEY order_id (order_id),
  UNIQUE KEY token_hash (token_hash)
) {$charset};
CREATE TABLE {$lines} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  quote_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  variation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  quantity INT UNSIGNED NOT NULL,
  name VARCHAR(200) NOT NULL,
  unit_price DECIMAL(19,4) NULL,
  stock_snapshot INT NULL,
  PRIMARY KEY  (id),
  KEY quote_id (quote_id)
) {$charset};";
	}
}
