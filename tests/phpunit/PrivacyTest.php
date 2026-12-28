<?php
/**
 * Privacy\Handlers: the personal-data exporter, eraser and suggested policy text (SPEC §9, F7, §13).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Privacy\Handlers;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\TokenService;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test setup on our own tables.

/**
 * Covers SPEC F7 and §12 PrivacyTest.
 */
class PrivacyTest extends WP_UnitTestCase {

	/**
	 * Quote store.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * The handlers under test.
	 *
	 * @var Handlers
	 */
	private $handlers;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		Lifecycle::install();
		$wpdb->query( 'DELETE FROM ' . Lifecycle::lines_table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::quotes_table() );
		$this->repository = new Repository();
		$this->handlers   = new Handlers( $this->repository );
	}

	private function quote( string $email, string $name = 'Sam Doe' ): int {
		$id = $this->repository->create(
			array(
				'name'     => $name,
				'email'    => $email,
				'note'     => 'Call me on 0123',
				'currency' => 'USD',
			),
			array(
				array(
					'product_id' => 11,
					'quantity'   => 2,
					'name'       => 'Blue widget',
					'unit_price' => '5.00',
				),
				array(
					'product_id' => 12,
					'quantity'   => 1,
					'name'       => 'Red widget',
				),
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * Three quotes for Sam (mixed case), one for someone else.
	 *
	 * @return array{sam: int[], other: int}
	 */
	private function seed(): array {
		$sam   = array( $this->quote( 'Sam@Example.com' ), $this->quote( 'sam@example.com' ), $this->quote( 'SAM@example.com' ) );
		$other = $this->quote( 'other@example.com', 'Other Person' );
		return array(
			'sam'   => $sam,
			'other' => $other,
		);
	}

	private function value( array $item, string $name ): string {
		foreach ( $item['data'] as $field ) {
			if ( $name === $field['name'] ) {
				return $field['value'];
			}
		}
		$this->fail( "No field $name" );
	}

	public function test_handlers_are_registered_with_wordpress() {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filters.
		$this->assertArrayHasKey( Handlers::ID, apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		$this->assertArrayHasKey( Handlers::ID, apply_filters( 'wp_privacy_personal_data_erasers', array() ) );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	public function test_export_returns_only_that_emails_quotes_with_seven_fields() {
		$ids    = $this->seed();
		$result = $this->handlers->export( 'sam@example.com', 1 );

		$this->assertTrue( $result['done'] );
		$this->assertSame(
			array_map( static fn( $id ) => 'perfquote-quote-' . $id, $ids['sam'] ),
			array_column( $result['data'], 'item_id' )
		);
		$item = $result['data'][0];
		$this->assertSame( 'perfquote-quotes', $item['group_id'] );
		$this->assertSame( 'Quote requests', $item['group_label'] );
		$this->assertSame( array( 'Quote number', 'Date', 'Name', 'Email', 'Note', 'Lines', 'Status' ), array_column( $item['data'], 'name' ) );
		$this->assertSame( (string) $ids['sam'][0], $this->value( $item, 'Quote number' ) );
		$this->assertSame( 'Sam Doe', $this->value( $item, 'Name' ) );
		$this->assertSame( 'Sam@Example.com', $this->value( $item, 'Email' ) );
		$this->assertSame( 'Call me on 0123', $this->value( $item, 'Note' ) );
		$this->assertSame( 'Blue widget × 2, Red widget × 1', $this->value( $item, 'Lines' ) );
		$this->assertSame( 'New', $this->value( $item, 'Status' ) );
		$this->assertNotSame( '', $this->value( $item, 'Date' ) );
	}

	public function test_export_pages_by_fifty() {
		for ( $i = 0; $i < 51; $i++ ) {
			$this->quote( 'sam@example.com' );
		}
		$first  = $this->handlers->export( 'sam@example.com', 1 );
		$second = $this->handlers->export( 'sam@example.com', 2 );

		$this->assertCount( 50, $first['data'] );
		$this->assertFalse( $first['done'] );
		$this->assertCount( 1, $second['data'] );
		$this->assertTrue( $second['done'] );
	}

	public function test_erase_anonymises_that_emails_quotes_and_revokes_their_links() {
		$ids    = $this->seed();
		$tokens = new TokenService( $this->repository );
		$token  = $tokens->issue( $ids['sam'][0] );
		$this->assertIsString( $token );
		$this->assertIsString( $tokens->issue( $ids['other'] ) );
		$other_before = $this->repository->get( $ids['other'] );

		$result = $this->handlers->erase( 'sam@example.com', 1 );

		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertSame( array(), $result['messages'] );
		$this->assertTrue( $result['done'] );
		foreach ( $ids['sam'] as $id ) {
			$quote = $this->repository->get( $id );
			$this->assertSame( wp_privacy_anonymize_data( 'text' ), $quote['name'] );
			$this->assertSame( wp_privacy_anonymize_data( 'email' ), $quote['email'] );
			$this->assertNull( $quote['note'] );
			$this->assertNull( $quote['token_hash'] );
			$this->assertSame( 'new', $quote['status'] );
			$this->assertCount( 2, $this->repository->lines( $id ) );
		}
		$this->assertNull( $tokens->find( $token ) );
		$this->assertSame( $other_before, $this->repository->get( $ids['other'] ) );
		$this->assertSame( array(), $this->repository->ids_by_email( 'sam@example.com', 50 ) );

		$again = $this->handlers->erase( 'sam@example.com', 1 );
		$this->assertFalse( $again['items_removed'] );
		$this->assertTrue( $again['done'] );
	}

	public function test_export_and_erase_find_a_plus_tagged_mixed_case_quote_and_not_the_untagged_address() {
		$tagged   = $this->quote( 'Ann.Lee+Quotes@Example.com', 'Ann Lee' );
		$untagged = $this->quote( 'ann.lee@example.com', 'Ann Plain' );

		$export = $this->handlers->export( 'ann.lee+quotes@example.com', 1 );
		$this->assertSame( array( 'perfquote-quote-' . $tagged ), array_column( $export['data'], 'item_id' ) );
		$this->assertSame( 'Ann.Lee+Quotes@Example.com', $this->value( $export['data'][0], 'Email' ) );

		$plain = $this->handlers->export( 'ann.lee@example.com', 1 );
		$this->assertSame( array( 'perfquote-quote-' . $untagged ), array_column( $plain['data'], 'item_id' ) );

		$tokens = new TokenService( $this->repository );
		$token  = $tokens->issue( $tagged );
		$this->assertIsString( $token );

		$this->handlers->erase( 'ANN.LEE+QUOTES@example.com', 1 );
		$this->assertSame( wp_privacy_anonymize_data( 'email' ), $this->repository->get( $tagged )['email'] );
		$this->assertNull( $tokens->find( $token ) );
		$this->assertSame( 'ann.lee@example.com', $this->repository->get( $untagged )['email'] );
	}

	public function test_erase_leaves_orders_alone() {
		StoreFixture::require_woocommerce( $this );
		$order = wc_create_order();
		$order->set_billing_email( 'sam@example.com' );
		$order->set_billing_first_name( 'Sam' );
		$order->save();
		$ids = $this->seed();
		$this->repository->update( $ids['sam'][0], array( 'order_id' => $order->get_id() ) );

		$this->handlers->erase( 'sam@example.com', 1 );

		$after = wc_get_order( $order->get_id() );
		$this->assertSame( 'sam@example.com', $after->get_billing_email() );
		$this->assertSame( 'Sam', $after->get_billing_first_name() );
		$this->assertSame( $order->get_id(), $this->repository->get( $ids['sam'][0] )['order_id'] );
	}

	public function test_erase_works_through_more_than_one_page() {
		for ( $i = 0; $i < 51; $i++ ) {
			$this->quote( 'sam@example.com' );
		}
		$first = $this->handlers->erase( 'sam@example.com', 1 );
		$this->assertFalse( $first['done'] );
		$second = $this->handlers->erase( 'sam@example.com', 2 );
		$this->assertTrue( $second['done'] );
		$this->assertTrue( $second['items_removed'] );
		$this->assertSame( array(), $this->repository->ids_by_email( 'sam@example.com', 50 ) );
	}

	public function test_privacy_policy_content_is_registered() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		set_current_screen( 'dashboard' );
		// Core accepts the text only while admin_init runs; mark it as running rather than firing every admin_init hook.
		$GLOBALS['wp_current_filter'][] = 'admin_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
		Handlers::add_policy_text();
		array_pop( $GLOBALS['wp_current_filter'] );
		set_current_screen( 'front' );

		$content = new \ReflectionProperty( \WP_Privacy_Policy_Content::class, 'policy_content' );
		$content->setAccessible( true );
		$plugins = array_column( (array) $content->getValue(), 'policy_text', 'plugin_name' );
		$this->assertArrayHasKey( 'Performant Request a Quote', $plugins );
		$this->assertStringContainsString( '24 months', $plugins['Performant Request a Quote'] );
		$this->assertStringContainsString( 'cookie', $plugins['Performant Request a Quote'] );
		$this->assertNotFalse( has_action( 'admin_init', array( Handlers::class, 'add_policy_text' ) ) );
	}

	/**
	 * Set a quote's last change directly (update() always moves it to now).
	 *
	 * @param int    $id      Quote id.
	 * @param string $updated GMT datetime.
	 * @param array  $fields  More columns.
	 */
	private function age( int $id, string $updated, array $fields = array() ): void {
		global $wpdb;
		$wpdb->update( Lifecycle::quotes_table(), array( 'updated_gmt' => $updated ) + $fields, array( 'id' => $id ) );
	}

	private function months_ago( int $months ): string {
		return Handlers::cutoff( time(), $months );
	}

	private function line_count( int $quote_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Lifecycle::lines_table() . ' WHERE quote_id = %d', $quote_id ) );
	}

	public function test_purge_is_attached_to_the_daily_event() {
		$this->assertTrue( (bool) has_action( Lifecycle::EVENT ) );
		$attached = array();
		foreach ( $GLOBALS['wp_filter'][ Lifecycle::EVENT ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Handlers ) {
					$attached[] = $callback['function'][1];
				}
			}
		}
		$this->assertSame( array( 'purge' ), $attached );
	}

	public function test_purge_deletes_quotes_past_the_retention_with_their_lines_and_keeps_the_order() {
		StoreFixture::require_woocommerce( $this );
		$old    = $this->quote( 'old@example.com' );
		$recent = $this->quote( 'recent@example.com' );
		$order  = wc_create_order();
		$order->update_meta_data( '_perfquote_quote_id', $old );
		$order->save();
		$this->age(
			$old,
			$this->months_ago( 25 ),
			array(
				'status'   => 'paid',
				'order_id' => $order->get_id(),
			)
		);
		$this->age( $recent, $this->months_ago( 23 ), array( 'status' => 'paid' ) );

		$this->handlers->purge();

		$this->assertNull( $this->repository->get( $old ) );
		$this->assertSame( 0, $this->line_count( $old ) );
		$this->assertNotNull( $this->repository->get( $recent ) );
		$this->assertSame( 2, $this->line_count( $recent ) );
		$kept = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $kept );
		$this->assertSame( (string) $old, (string) $kept->get_meta( '_perfquote_quote_id' ) );
	}

	public function test_purge_takes_every_status() {
		foreach ( Repository::STATUSES as $status ) {
			$id = $this->quote( $status . '@example.com' );
			$this->age( $id, $this->months_ago( 25 ), array( 'status' => $status ) );
		}
		$this->handlers->purge();
		$this->assertSame( 0, $this->repository->count() );
	}

	public function test_the_retention_filter_moves_the_cut_off() {
		$id = $this->quote( 'sam@example.com' );
		$this->age( $id, gmdate( 'Y-m-d H:i:s', time() - 45 * DAY_IN_SECONDS ) );

		$this->handlers->purge();
		$this->assertNotNull( $this->repository->get( $id ), 'Kept at the default 24 months.' );

		$one = static function () {
			return 1;
		};
		add_filter( 'perfquote_retention_months', $one );
		$this->handlers->purge();
		remove_filter( 'perfquote_retention_months', $one );
		$this->assertNull( $this->repository->get( $id ) );
	}

	public function test_cutoff_counts_calendar_months() {
		$this->assertSame( '2024-12-26 04:00:00', Handlers::cutoff( gmmktime( 4, 0, 0, 12, 26, 2026 ), 24 ) );
		$this->assertSame( '2026-02-28 10:30:00', Handlers::cutoff( gmmktime( 10, 30, 0, 3, 31, 2026 ), 1 ) );
		$this->assertSame( '2024-02-29 00:00:00', Handlers::cutoff( gmmktime( 0, 0, 0, 3, 31, 2024 ), 1 ) );
		$this->assertSame( '2025-12-15 00:00:00', Handlers::cutoff( gmmktime( 0, 0, 0, 1, 15, 2026 ), 1 ) );
		$this->assertSame( '2016-01-01 00:00:00', Handlers::cutoff( gmmktime( 0, 0, 0, 1, 1, 2026 ), 120 ) );
	}

	public function test_five_thousand_stale_quotes_are_purged_in_resumable_batches() {
		global $wpdb;
		wp_clear_scheduled_hook( Lifecycle::EVENT );
		$table = Lifecycle::quotes_table();
		$old   = $this->months_ago( 30 );
		for ( $i = 0; $i < 25; $i++ ) {
			$values = array();
			for ( $j = 0; $j < 200; $j++ ) {
				$values[] = $wpdb->prepare( "('closed','Bulk','bulk@example.com','USD',%s,%s)", $old, $old );
			}
			$wpdb->query( "INSERT INTO {$table} (status,name,email,currency,created_gmt,updated_gmt) VALUES " . implode( ',', $values ) );
		}
		$handlers = new Handlers( new Repository( 100000 ), 0.0 );
		$this->assertSame( 5000, $this->repository->count() );

		$handlers->purge();
		$this->assertSame( 4800, $this->repository->count() );
		$this->assertSame( 1, $this->resume_events() );

		for ( $i = 0; $i < 30; $i++ ) {
			$handlers->purge();
		}
		$this->assertSame( 0, $this->repository->count() );
		$this->assertSame( 1, $this->resume_events() );
	}

	/**
	 * Events waiting on the daily hook.
	 */
	private function resume_events(): int {
		$count = 0;
		foreach ( (array) _get_cron_array() as $hooks ) {
			if ( isset( $hooks[ Lifecycle::EVENT ] ) ) {
				$count += count( $hooks[ Lifecycle::EVENT ] );
			}
		}
		return $count;
	}
}
