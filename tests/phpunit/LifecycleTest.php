<?php
/**
 * Lifecycle: tables, version, daily event, deactivation, uninstall.
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers SPEC §14.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::uninstall_site();
		delete_option( 'perfquote_settings' );
	}

	private function columns( string $table ): array {
		global $wpdb;
		return $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	private function keys( string $table ): array {
		global $wpdb;
		$keys = array();
		foreach ( $wpdb->get_results( "SHOW INDEX FROM {$table}" ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$keys[ $row->Key_name ] = (int) $row->Non_unique; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		}
		ksort( $keys );
		return $keys;
	}

	private function insert_quote( $order_id ) {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$result = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::quotes_table(),
			array(
				'name'        => 'A',
				'email'       => 'a@example.com',
				'created_gmt' => '2026-01-01 00:00:00',
				'updated_gmt' => '2026-01-01 00:00:00',
				'currency'    => 'USD',
				'order_id'    => $order_id,
			)
		);
		$wpdb->suppress_errors( false );
		return $result;
	}

	public function test_install_creates_both_tables_and_is_idempotent() {
		$this->assertSame( '', Lifecycle::install() );
		$this->assertSame(
			array( 'id', 'status', 'name', 'email', 'note', 'created_gmt', 'updated_gmt', 'sent_gmt', 'expires_gmt', 'token_hash', 'order_id', 'currency', 'prices_include_tax', 'shipping_amount', 'store_note', 'last_error', 'reminded' ),
			$this->columns( Lifecycle::quotes_table() )
		);
		$this->assertSame(
			array( 'id', 'quote_id', 'product_id', 'variation_id', 'quantity', 'name', 'unit_price', 'stock_snapshot' ),
			$this->columns( Lifecycle::lines_table() )
		);
		$this->assertSame(
			array(
				'PRIMARY'     => 0,
				'email'       => 1,
				'expires_gmt' => 1,
				'order_id'    => 0,
				'status'      => 1,
				'token_hash'  => 0,
			),
			$this->keys( Lifecycle::quotes_table() )
		);
		$this->assertSame(
			array(
				'PRIMARY'  => 0,
				'quote_id' => 1,
			),
			$this->keys( Lifecycle::lines_table() )
		);
		$this->assertSame( 2, (int) get_option( 'perfquote_db_version' ) );
		$autoload = $GLOBALS['wpdb']->get_var( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'perfquote_db_version'" ); // phpcs:ignore WordPress.DB
		$this->assertContains( $autoload, array( 'yes', 'on', 'auto-on', 'auto' ) );

		$this->assertSame( '', Lifecycle::install() );
		$this->assertSame( 17, count( $this->columns( Lifecycle::quotes_table() ) ) );
	}

	public function test_activation_creates_the_settings_option_autoloaded_and_keeps_saved_values() {
		global $wpdb;
		Lifecycle::activate_site();
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perfquote_settings' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'yes', 'on', 'auto-on', 'auto' ), 'read with the options WordPress already loads' );
		$this->assertArrayHasKey( 'perfquote_settings', wp_load_alloptions( true ) );

		update_option( 'perfquote_settings', array( 'expiry_days' => 9 ), true );
		Lifecycle::activate_site();
		$this->assertSame( array( 'expiry_days' => 9 ), get_option( 'perfquote_settings' ) );
	}

	public function test_one_order_per_quote() {
		Lifecycle::install();
		$this->assertSame( 1, $this->insert_quote( null ) );
		$this->assertSame( 1, $this->insert_quote( null ) );
		$this->assertSame( 1, $this->insert_quote( 55 ) );
		$this->assertFalse( $this->insert_quote( 55 ) );
	}

	public function test_ready_costs_no_query_and_admin_init_installs() {
		global $wpdb;
		Lifecycle::install();
		$before = $wpdb->num_queries;
		$this->assertTrue( Lifecycle::ready() );
		$this->assertSame( $before, $wpdb->num_queries );

		delete_option( 'perfquote_db_version' );
		$this->assertFalse( Lifecycle::ready() );
		Lifecycle::maybe_install();
		$this->assertTrue( Lifecycle::ready() );
	}

	public function test_failed_install_is_stored_and_not_retried() {
		$fail = static function ( $query ) {
			return 0 === stripos( ltrim( $query ), 'CREATE' ) ? 'SELECT 1' : $query;
		};
		add_filter( 'query', $fail, 20 );
		ob_start();
		$error = Lifecycle::install();
		$out   = ob_get_clean();
		$this->assertNotSame( '', $error );
		$this->assertSame( '', $out );
		$this->assertSame( $error, Lifecycle::state()['db_error'] );
		$this->assertFalse( get_option( 'perfquote_db_version' ) );

		$calls = 0;
		$count = static function ( $query ) use ( &$calls ) {
			if ( 0 === stripos( ltrim( $query ), 'CREATE' ) ) {
				++$calls;
			}
			return $query;
		};
		add_filter( 'query', $count, 1 );
		Lifecycle::maybe_install();
		$this->assertSame( 0, $calls );
		remove_filter( 'query', $fail, 20 );
		remove_filter( 'query', $count, 1 );
	}

	public function test_activate_schedules_once_and_deactivate_keeps_data() {
		Lifecycle::activate();
		Lifecycle::activate();
		$this->assertNotFalse( wp_next_scheduled( 'perfquote_daily' ) );
		$this->assertCount( 1, array_filter( _get_cron_array(), static fn( $hooks ) => isset( $hooks['perfquote_daily'] ) ) );

		$product = self::factory()->post->create();
		add_post_meta( $product, '_perfquote_only', '1' );
		update_option( 'perfquote_settings', array( 'a' => 1 ) );
		Lifecycle::deactivate();
		$this->assertFalse( wp_next_scheduled( 'perfquote_daily' ) );
		$this->assertTrue( Lifecycle::ready() );
		$this->assertSame( array( 'a' => 1 ), get_option( 'perfquote_settings' ) );
		$this->assertSame( '1', get_post_meta( $product, '_perfquote_only', true ) );
		$this->assertSame( array( 'id' ), array_slice( $this->columns( Lifecycle::lines_table() ), 0, 1 ) );
	}

	private function seed(): array {
		Lifecycle::activate();
		$product = self::factory()->post->create();
		$term    = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$other   = self::factory()->post->create();
		add_post_meta( $product, '_perfquote_only', '1' );
		add_term_meta( $term, '_perfquote_only', '1' );
		add_post_meta( $other, '_perfquote_quote_id', '9' );
		set_transient( 'perfquote_rl_x', 3, HOUR_IN_SECONDS );
		update_option( 'perfquote_settings', array( 'keep_data' => false ) );
		return array( $product, $term, $other );
	}

	public function test_uninstall_removes_everything_but_orders_meta() {
		global $wpdb;
		list( $product, $term, $other ) = $this->seed();
		Lifecycle::uninstall_site();
		$wpdb->suppress_errors( true );
		foreach ( array( Lifecycle::quotes_table(), Lifecycle::lines_table() ) as $table ) {
			$this->assertFalse( $wpdb->query( "SELECT 1 FROM {$table} LIMIT 0" ) ); // phpcs:ignore WordPress.DB
		}
		$wpdb->suppress_errors( false );
		foreach ( array( 'perfquote_settings', 'perfquote_db_version', 'perfquote_state' ) as $option ) {
			$this->assertFalse( get_option( $option ) );
		}
		$this->assertSame( '', get_post_meta( $product, '_perfquote_only', true ) );
		$this->assertSame( '', get_term_meta( $term, '_perfquote_only', true ) );
		$this->assertFalse( get_transient( 'perfquote_rl_x' ) );
		$this->assertFalse( wp_next_scheduled( 'perfquote_daily' ) );
		$this->assertSame( '9', get_post_meta( $other, '_perfquote_quote_id', true ) );
	}

	public function test_keep_data_keeps_everything() {
		list( $product ) = $this->seed();
		update_option( 'perfquote_settings', array( 'keep_data' => true ) );
		Lifecycle::uninstall_site();
		$this->assertTrue( Lifecycle::ready() );
		$this->assertSame( array( 'keep_data' => true ), get_option( 'perfquote_settings' ) );
		$this->assertSame( '1', get_post_meta( $product, '_perfquote_only', true ) );
		$this->assertSame( 3, get_transient( 'perfquote_rl_x' ) );
		$this->assertSame( 17, count( $this->columns( Lifecycle::quotes_table() ) ) );
	}
}
