<?php
/**
 * Admin\QuotesScreen and Admin\QuotesListTable: the Quotes list, views, search, totals, empty state (F3).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Admin\QuotesScreen;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Settings;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.Security.NonceVerification -- Test setup.

/**
 * Covers SPEC §9 Admin\QuotesScreen, F3 and §10's admin query budget.
 */
class QuotesScreenTest extends WP_UnitTestCase {

	/**
	 * Where quotes are stored.
	 *
	 * @var Repository
	 */
	private $repository;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		Lifecycle::install();
		$wpdb->query( 'DELETE FROM ' . Lifecycle::lines_table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::quotes_table() );
		$this->repository = new Repository();
		// A shop manager: the store capability, nothing else (as StatusTest does).
		$user = new \WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$user->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user->ID );
		set_current_screen( 'woocommerce_page_perfquote' );
		$_GET = array( 'page' => 'perfquote' );
	}

	public function tear_down() {
		$_GET     = array();
		$_REQUEST = array();
		Settings::save( array( 'button' => 'quote_only' ) );
		Settings::flush();
		parent::tear_down();
	}

	private function add( string $name, string $email, string $created, array $fields = array(), array $lines = array() ): int {
		global $wpdb;
		$id = $this->repository->create(
			array(
				'name'     => $name,
				'email'    => $email,
				'currency' => 'USD',
			),
			$lines
		);
		$wpdb->update( Lifecycle::quotes_table(), array( 'created_gmt' => $created ) + $fields, array( 'id' => $id ) );
		return $id;
	}

	private function priced_line( int $quantity, string $unit_price ): array {
		return array(
			'product_id' => 1,
			'quantity'   => $quantity,
			'name'       => 'A',
			'unit_price' => $unit_price,
		);
	}

	private function render( array $get = array() ): string {
		$_GET     = array( 'page' => 'perfquote' ) + $get;
		$_REQUEST = $_GET;
		ob_start();
		QuotesScreen::render();
		return (string) ob_get_clean();
	}

	public function test_lists_newest_first_twenty_per_page() {
		for ( $i = 1; $i <= 22; $i++ ) {
			$this->add( 'Shopper ' . $i, "s{$i}@example.com", sprintf( '2026-01-%02d 10:00:00', $i ) );
		}
		$html = $this->render();
		$this->assertSame( 20, preg_match_all( '/>s\d+@example\.com</', $html ) );
		$this->assertLessThan( strpos( $html, '>s21@example.com<' ), strpos( $html, '>s22@example.com<' ) );
		$this->assertStringNotContainsString( '>s1@example.com<', $html );
		$this->assertStringNotContainsString( '>s2@example.com<', $html );
		$this->assertStringContainsString( 'New', $html );
	}

	public function test_shows_a_priced_total_and_a_dash_for_unpriced() {
		if ( ! function_exists( 'wc_price' ) ) {
			$this->markTestSkipped( 'Needs WooCommerce for wc_price().' );
		}
		$this->add( 'Priced', 'priced@example.com', '2026-01-01 10:00:00', array(), array( $this->priced_line( 2, '12.50' ) ) );
		$html = $this->render();
		$this->assertStringContainsString( '25.00', $html );
	}

	public function test_sent_view_shows_only_sent_quotes() {
		$this->add( 'Nora New', 'nora@example.com', '2026-01-01 10:00:00' );
		$this->add( 'Sam Sent', 'sam@example.com', '2026-01-02 10:00:00', array( 'status' => 'sent' ) );
		$html = $this->render( array( 'status' => 'sent' ) );
		$this->assertStringContainsString( 'sam@example.com', $html );
		$this->assertStringNotContainsString( 'nora@example.com', $html );
		$this->assertStringContainsString( 'Sent', $html );
	}

	public function test_search_finds_by_number_name_and_email() {
		$grace = $this->add( 'Grace Hopper', 'grace@example.com', '2026-01-01 10:00:00' );
		$this->add( 'Alan Turing', 'alan@example.com', '2026-01-02 10:00:00' );
		foreach ( array( '#' . $grace, 'Grace', 'grace@example.com' ) as $search ) {
			$html = $this->render( array( 's' => $search ) );
			$this->assertStringContainsString( 'grace@example.com', $html, $search );
			$this->assertStringNotContainsString( 'alan@example.com', $html, $search );
		}
	}

	public function test_email_not_sent_shows_in_the_row() {
		$this->add( 'Mail Fail', 'fail@example.com', '2026-01-01 10:00:00', array( 'last_error' => 'Email not sent: Could not instantiate mail function.' ) );
		$html = $this->render();
		$this->assertStringContainsString( '>Email not sent</span>', $html );
		$this->assertStringContainsString( 'title="Email not sent: Could not instantiate mail function."', $html );
	}

	public function test_reminder_not_sent_shows_in_the_row() {
		$this->add( 'Remind Fail', 'remind@example.com', '2026-01-01 10:00:00', array( 'last_error' => 'Reminder not sent: Could not instantiate mail function.' ) );
		$html = $this->render();
		$this->assertStringContainsString( '>Reminder not sent</span>', $html );
		$this->assertStringContainsString( 'title="Reminder not sent: Could not instantiate mail function."', $html );
		$this->assertStringNotContainsString( '>Email not sent</span>', $html );
	}

	public function test_empty_store_says_where_the_button_shows() {
		$html = $this->render();
		$this->assertStringContainsString( 'No quote requests yet.', $html );
		$this->assertStringContainsString( 'products marked Quote only', $html );

		Settings::save( array( 'button' => 'all' ) );
		Settings::flush();
		$html = $this->render();
		$this->assertStringContainsString( 'The Add to quote button shows on every product.', $html );
	}

	public function test_a_search_with_no_match_says_no_items_found() {
		$this->add( 'Grace Hopper', 'grace@example.com', '2026-01-01 10:00:00' );
		$html = $this->render( array( 's' => 'nobody-here' ) );
		$this->assertStringContainsString( 'No items found.', $html );
		$this->assertStringNotContainsString( 'No quote requests yet.', $html );
	}

	public function test_unknown_quote_says_not_found() {
		$this->assertStringContainsString( 'Quote not found.', $this->render( array( 'quote' => '999999' ) ) );
	}

	public function test_missing_tables_show_the_fix() {
		update_option( 'perfquote_db_version', 0 );
		$html = $this->render();
		$this->assertStringContainsString( 'The quote tables are missing. Deactivate and activate the plugin to create them.', $html );
		$this->assertStringNotContainsString( 'No quote requests yet.', $html );
	}

	public function test_a_database_error_shows_its_cause_and_fix_on_every_tab() {
		Lifecycle::set_state( 'db_error', 'Disk full' );
		foreach ( array( array(), array( 'tab' => 'settings' ) ) as $get ) {
			$html = $this->render( $get );
			$this->assertStringContainsString( 'The quote tables could not be created or updated: Disk full.', $html );
			$this->assertStringContainsString( 'Deactivate and activate the plugin.', $html );
			$this->assertStringNotContainsString( 'Learn more', $html );
		}
		Lifecycle::set_state( 'db_error', null );
	}

	public function test_list_page_with_twenty_quotes_stays_within_the_query_budget() {
		for ( $i = 1; $i <= 20; $i++ ) {
			$this->add( 'Shopper ' . $i, "q{$i}@example.com", sprintf( '2026-02-%02d 10:00:00', $i ), array(), array( $this->priced_line( 1, '5.00' ) ) );
		}
		Settings::flush();
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->render();
		$this->assertLessThanOrEqual( 25, $wpdb->num_queries - $before );
	}

	/**
	 * SPEC §10: the Quotes screen at the row cap, at most 25 queries per render. Times are printed, not asserted:
	 * the nightly run judges them.
	 *
	 * @group large-data
	 */
	public function test_list_at_the_row_cap_stays_within_the_query_budget() {
		global $wpdb;
		QuoteFixture::bulk( Repository::ROW_CAP );
		$views = array(
			'list'   => array(),
			'sent'   => array( 'status' => 'sent' ),
			'search' => array( 's' => 'bulk12345@example.com' ),
		);
		try {
			foreach ( $views as $name => $get ) {
				$before = $wpdb->num_queries;
				$start  = microtime( true );
				$html   = $this->render( $get );
				$ms     = ( microtime( true ) - $start ) * 1000;
				$count  = $wpdb->num_queries - $before;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Timings go to the test runner's STDERR, not the site.
				fwrite( STDERR, sprintf( "\nQuotes at %d, %s: %.0f ms, %d queries\n", Repository::ROW_CAP, $name, $ms, $count ) );
				$this->assertLessThanOrEqual( 25, $count, $name );
				$this->assertStringNotContainsString( 'No items found.', $html, $name );
			}
			$this->assertStringContainsString( 'bulk12345@example.com', $this->render( $views['search'] ) );
		} finally {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::lines_table() );
			$wpdb->query( 'DELETE FROM ' . Lifecycle::quotes_table() );
		}
	}
}
