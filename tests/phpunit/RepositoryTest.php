<?php
/**
 * Quote\Repository: quotes and lines, list and search, row cap, database errors.
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test setup on our own tables.

/**
 * Covers SPEC §9 Quote\Repository and F3's list.
 */
class RepositoryTest extends WP_UnitTestCase {

	/**
	 * The repository under test.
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
	}

	private function quote( array $fields = array() ): array {
		return $fields + array(
			'name'     => 'Grace Hopper',
			'email'    => 'grace@example.com',
			'currency' => 'USD',
		);
	}

	private function line( int $product_id, int $quantity = 1 ): array {
		return array(
			'product_id' => $product_id,
			'quantity'   => $quantity,
			'name'       => 'Product ' . $product_id,
		);
	}

	/**
	 * Set columns the repository does not write (id, created_gmt) directly.
	 *
	 * @param int   $id     Quote id.
	 * @param array $fields Columns.
	 */
	private function set_raw( int $id, array $fields ): void {
		global $wpdb;
		$wpdb->update( Lifecycle::quotes_table(), $fields, array( 'id' => $id ) );
		if ( isset( $fields['id'] ) ) {
			$wpdb->update( Lifecycle::lines_table(), array( 'quote_id' => $fields['id'] ), array( 'quote_id' => $id ) );
		}
	}

	/**
	 * Whether a table exists right now (SHOW TABLES is not rewritten by the test base).
	 *
	 * @param string $table Full table name.
	 * @return int 1 or 0.
	 */
	private function table_exists( string $table ): int {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->get_var( "SELECT 1 FROM {$table} LIMIT 1" );
		$exists = '' === $wpdb->last_error ? 1 : 0;
		$wpdb->suppress_errors( $suppressed );
		return $exists;
	}

	private function line_count( int $quote_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Lifecycle::lines_table() . ' WHERE quote_id = %d', $quote_id ) );
	}

	public function test_create_stores_a_new_quote_and_its_lines() {
		$id = $this->repository->create( $this->quote( array( 'status' => 'paid' ) ), array( $this->line( 7, 2 ), $this->line( 8 ), $this->line( 9, 3 ) ) );
		$this->assertIsInt( $id );

		$quote = $this->repository->get( $id );
		$this->assertSame( $id, $quote['id'] );
		$this->assertSame( 'new', $quote['status'] );
		$this->assertSame( 'Grace Hopper', $quote['name'] );
		$this->assertSame( $quote['created_gmt'], $quote['updated_gmt'] );

		$lines = $this->repository->lines( $id );
		$this->assertCount( 3, $lines );
		$this->assertSame( array( 7, 8, 9 ), array_column( $lines, 'product_id' ) );
		$this->assertSame( array( 2, 1, 3 ), array_column( $lines, 'quantity' ) );
		$this->assertSame( 0, $lines[0]['variation_id'] );
		$this->assertNull( $lines[0]['unit_price'] );
		$this->assertLessThan( $lines[1]['id'], $lines[0]['id'] );
		$this->assertSame( 1, $this->repository->count() );
		$this->assertNull( $this->repository->get( $id + 1 ) );
	}

	public function test_a_failed_lines_insert_leaves_no_quote() {
		$lines = Lifecycle::lines_table();
		$break = static function ( $sql ) use ( $lines ) {
			return 0 === strpos( $sql, "INSERT INTO {$lines}" ) ? str_replace( $lines, $lines . '_missing', $sql ) : $sql;
		};
		add_filter( 'query', $break );
		$result = $this->repository->create( $this->quote(), array( $this->line( 1 ) ) );
		remove_filter( 'query', $break );

		$this->assertWPError( $result );
		$this->assertSame( 'perfquote_db', $result->get_error_code() );
		$this->assertSame( 0, $this->repository->count() );
	}

	public function test_update_ignores_other_columns_and_moves_updated_gmt() {
		$id = $this->repository->create( $this->quote(), array() );
		$this->set_raw( $id, array( 'updated_gmt' => '2020-01-01 00:00:00' ) );

		$this->assertTrue(
			$this->repository->update(
				$id,
				array(
					'store_note'  => 'Thanks',
					'created_gmt' => '1999-01-01 00:00:00',
					'bogus'       => 'x',
				)
			)
		);
		$quote = $this->repository->get( $id );
		$this->assertSame( 'Thanks', $quote['store_note'] );
		$this->assertNotSame( '1999-01-01 00:00:00', $quote['created_gmt'] );
		$this->assertNotSame( '2020-01-01 00:00:00', $quote['updated_gmt'] );
	}

	public function test_update_lines_ignores_a_line_of_another_quote() {
		$mine    = $this->repository->create( $this->quote(), array( $this->line( 1 ) ) );
		$other   = $this->repository->create( $this->quote(), array( $this->line( 2 ) ) );
		$line    = $this->repository->lines( $mine )[0]['id'];
		$foreign = $this->repository->lines( $other )[0]['id'];
		$this->set_raw( $mine, array( 'updated_gmt' => '2020-01-01 00:00:00' ) );

		$this->repository->update_lines(
			$mine,
			array(
				$line    => array(
					'unit_price' => '12.50',
					'quantity'   => 4,
					'product_id' => 99,
				),
				$foreign => array( 'unit_price' => '1.00' ),
			)
		);
		$updated = $this->repository->lines( $mine )[0];
		$this->assertSame( '12.5000', $updated['unit_price'] );
		$this->assertSame( 4, $updated['quantity'] );
		$this->assertSame( 1, $updated['product_id'] );
		$this->assertNull( $this->repository->lines( $other )[0]['unit_price'] );
		$this->assertNotSame( '2020-01-01 00:00:00', $this->repository->get( $mine )['updated_gmt'] );
	}

	public function test_compare_and_set_status_moves_once() {
		$id = $this->repository->create( $this->quote(), array() );
		$this->assertTrue( $this->repository->compare_and_set_status( $id, 'new', 'sent', array( 'expires_gmt' => '2030-01-01 00:00:00' ) ) );
		$this->assertFalse( $this->repository->compare_and_set_status( $id, 'new', 'sent' ) );
		$quote = $this->repository->get( $id );
		$this->assertSame( 'sent', $quote['status'] );
		$this->assertSame( '2030-01-01 00:00:00', $quote['expires_gmt'] );
	}

	public function test_find_by_token_hash() {
		$id   = $this->repository->create( $this->quote(), array() );
		$hash = str_repeat( 'a', 64 );
		$this->repository->update( $id, array( 'token_hash' => $hash ) );
		$this->assertSame( $id, $this->repository->find_by_token_hash( $hash )['id'] );
		$this->assertNull( $this->repository->find_by_token_hash( str_repeat( 'b', 64 ) ) );
		$this->assertNull( $this->repository->find_by_token_hash( '' ) );
	}

	public function test_list_pages_newest_first() {
		$ids = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$ids[] = $this->repository->create( $this->quote(), array() );
		}
		foreach ( $ids as $i => $id ) {
			// Two quotes per second: the id breaks the tie.
			$this->set_raw( $id, array( 'created_gmt' => gmdate( 'Y-m-d H:i:s', 1700000000 + intdiv( $i, 2 ) ) ) );
		}
		$expected = array_reverse( $ids );

		$first = $this->repository->list();
		$this->assertSame( 25, $first['total'] );
		$this->assertSame( array_slice( $expected, 0, 20 ), array_column( $first['rows'], 'id' ) );
		$second = $this->repository->list( array( 'page' => 2 ) );
		$this->assertSame( array_slice( $expected, 20 ), array_column( $second['rows'], 'id' ) );
		$this->assertCount( 25, $this->repository->list( array( 'per_page' => 500 ) )['rows'] );
	}

	public function test_list_filters_by_status_and_search() {
		$grace = $this->repository->create( $this->quote(), array() );
		$alan  = $this->repository->create(
			$this->quote(
				array(
					'name'  => 'Alan Turing',
					'email' => 'Alan@Example.org',
				)
			),
			array()
		);
		$odd   = $this->repository->create(
			$this->quote(
				array(
					'name'  => '100% Cotton_Co',
					'email' => 'odd@example.net',
				)
			),
			array()
		);
		$this->set_raw( $alan, array( 'id' => 42 ) );
		$this->repository->update( $grace, array( 'status' => 'sent' ) );

		$ids = function ( array $args ): array {
			$result = $this->repository->list( $args );
			$this->assertSame( count( $result['rows'] ), $result['total'] );
			return array_column( $result['rows'], 'id' );
		};
		$this->assertSame( array( $grace ), $ids( array( 'status' => 'sent' ) ) );
		$this->assertSame( array( $grace ), $ids( array( 'search' => 'hopp' ) ) );
		$this->assertSame( array( 42 ), $ids( array( 'search' => 'ALAN@EXAMPLE.ORG' ) ) );
		$this->assertSame( array( 42 ), $ids( array( 'search' => '42' ) ) );
		$this->assertSame( array( 42 ), $ids( array( 'search' => '#42' ) ) );
		$this->assertSame( array( $odd ), $ids( array( 'search' => '0% C' ) ) );
		$this->assertSame( array( $odd ), $ids( array( 'search' => 'n_C' ) ) );
		$this->assertSame( array( $odd ), $ids( array( 'search' => '%' ) ) );
		$this->assertSame( array( $odd ), $ids( array( 'search' => '_' ) ) );
		$this->assertSame(
			array(),
			$ids(
				array(
					'status' => 'sent',
					'search' => 'alan',
				)
			)
		);
	}

	public function test_counts_ids_by_email_and_delete() {
		$a = QuoteFixture::create( 3 );
		$b = QuoteFixture::create( 2, 'paid', array( 'email' => 'SHOPPER@example.com' ) );
		$c = QuoteFixture::create( 1, 'new', array( 'email' => 'other@example.com' ) );

		$counts = $this->repository->counts_by_status();
		$this->assertSame( 2, $counts['new'] );
		$this->assertSame( 1, $counts['paid'] );
		$this->assertSame( 0, $counts['expired'] );
		$this->assertSame( array( 'new', 'sent', 'accepted', 'paid', 'declined', 'closed', 'expired' ), array_keys( $counts ) );

		$this->assertSame( array( $a, $b ), $this->repository->ids_by_email( 'shopper@example.com', 10, 0 ) );
		$this->assertSame( array( $b ), $this->repository->ids_by_email( 'shopper@example.com', 1, 1 ) );

		$this->assertSame( 2, $this->repository->delete( array( $a, $b, 0 ) ) );
		$this->assertSame( 0, $this->line_count( $a ) + $this->line_count( $b ) );
		$this->assertSame( 1, $this->line_count( $c ) );
		$this->assertSame( 1, $this->repository->count() );
	}

	public function test_row_cap_purges_the_oldest_finished_quote() {
		$capped = new Repository( 5 );
		$ids    = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $capped->create( $this->quote(), array( $this->line( $i + 1 ) ) );
			$this->set_raw( $ids[ $i ], array( 'created_gmt' => gmdate( 'Y-m-d H:i:s', 1700000000 + $i ) ) );
		}
		$capped->update( $ids[0], array( 'status' => 'sent' ) );
		$capped->update( $ids[1], array( 'status' => 'expired' ) );

		$new = $capped->create( $this->quote(), array( $this->line( 9 ) ) );
		$this->assertIsInt( $new );
		$this->assertNull( $capped->get( $ids[1] ) );
		$this->assertSame( 0, $this->line_count( $ids[1] ) );
		$this->assertNotNull( $capped->get( $ids[0] ) );
		$this->assertSame( 5, $capped->count() );
	}

	public function test_row_cap_refuses_when_nothing_is_finished() {
		$capped = new Repository( 5 );
		for ( $i = 0; $i < 5; $i++ ) {
			$id = $capped->create( $this->quote(), array() );
			$capped->update( $id, array( 'status' => $i % 2 ? 'sent' : 'new' ) );
		}
		$result = $capped->create( $this->quote(), array( $this->line( 1 ) ) );
		$this->assertWPError( $result );
		$this->assertSame( 'perfquote_full', $result->get_error_code() );
		$this->assertSame( 5, $capped->count() );
	}

	public function test_due_to_expire_returns_sent_and_accepted_at_or_past_the_time_oldest_first() {
		$make  = function ( string $status, ?int $offset ): int {
			$id = $this->repository->create( $this->quote(), array() );
			$this->repository->update(
				$id,
				array(
					'status'      => $status,
					'expires_gmt' => null === $offset ? null : gmdate( 'Y-m-d H:i:s', time() + $offset ),
				)
			);
			return $id;
		};
		$now   = gmdate( 'Y-m-d H:i:s' );
		$late  = $make( 'sent', -10 );
		$early = $make( 'accepted', -100 );
		$make( 'sent', 3600 );
		$make( 'paid', -100 );
		$make( 'new', -100 );
		$make( 'sent', null );

		$ids = array_map( 'intval', array_column( $this->repository->due_to_expire( $now, 10 ), 'id' ) );
		$this->assertSame( array( $early, $late ), $ids );
		$this->assertCount( 1, $this->repository->due_to_expire( $now, 1 ) );
	}

	public function test_due_for_reminder_filters_and_orders_and_uses_the_expiry_index() {
		global $wpdb;
		$make  = function ( string $status, int $offset, ?string $reminded = null ): int {
			$id = $this->repository->create( $this->quote(), array() );
			$this->repository->update(
				$id,
				array(
					'status'      => $status,
					'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + $offset ),
					'reminded'    => $reminded,
				)
			);
			return $id;
		};
		$now   = gmdate( 'Y-m-d H:i:s' );
		$until = gmdate( 'Y-m-d H:i:s', time() + 1000 );
		$b     = $make( 'accepted', 500 );
		$a     = $make( 'sent', 100 );
		$c     = $make( 'sent', 500 );
		$make( 'sent', 100, $now );
		$make( 'paid', 100 );
		$make( 'sent', -100 );
		$make( 'sent', 5000 );

		$ids = array_map( 'intval', array_column( $this->repository->due_for_reminder( $now, $until, 10 ), 'id' ) );
		$this->assertSame( array( $a, $b, $c ), $ids );

		$table   = Lifecycle::quotes_table();
		$explain = $wpdb->get_results( $wpdb->prepare( "EXPLAIN SELECT * FROM {$table} WHERE status IN ('sent','accepted') AND reminded IS NULL AND expires_gmt > %s AND expires_gmt <= %s ORDER BY expires_gmt ASC, id ASC LIMIT 5", $now, $until ), ARRAY_A ); // phpcs:ignore WordPress.DB
		// A table this small may be scanned; the index must at least be a candidate (the planner picks it on real data).
		$this->assertStringContainsString( 'expires_gmt', (string) ( $explain[0]['possible_keys'] ?? '' ) );
	}

	public function test_a_missing_table_returns_nothing_and_prints_nothing() {
		global $wpdb;
		$shown   = $wpdb->show_errors( true );
		$table   = Lifecycle::quotes_table();
		$scratch = $table . '_scratch';
		// RENAME, not DROP: the test base rewrites DROP TABLE, so the real table may survive it.
		$wpdb->query( "RENAME TABLE {$table} TO {$scratch}" );
		$this->assertSame( 0, $this->table_exists( $table ), 'The table must really be gone for this test.' );

		try {
			$this->assertSame(
				array(
					'rows'  => array(),
					'total' => 0,
				),
				$this->repository->list()
			);
			$this->assertWPError( $this->repository->create( $this->quote(), array() ) );
			$this->assertNull( $this->repository->get( 1 ) );
			$this->assertFalse( $this->repository->compare_and_set_status( 1, 'new', 'sent' ) );
			$this->assertTrue( $wpdb->show_errors );
			$this->assertFalse( $wpdb->suppress_errors );
		} finally {
			$wpdb->show_errors( $shown );
			$wpdb->query( "RENAME TABLE {$scratch} TO {$table}" );
			$rename_error = $wpdb->last_error;
		}
		$this->assertSame( '', $rename_error, 'Renaming the table back failed.' );
		$this->assertSame( 1, $this->table_exists( Lifecycle::quotes_table() ), 'The table must be back for the next test.' );
	}

	public function test_compare_and_set_status_refuses_a_stale_from_and_changes_nothing() {
		$id = $this->repository->create( $this->quote(), array() );
		$this->set_raw( $id, array( 'updated_gmt' => '2020-01-01 00:00:00' ) );
		$this->assertFalse( $this->repository->compare_and_set_status( $id, 'sent', 'paid', array( 'expires_gmt' => '2030-01-01 00:00:00' ) ) );
		$quote = $this->repository->get( $id );
		$this->assertSame( 'new', $quote['status'] );
		$this->assertNull( $quote['expires_gmt'] );
		$this->assertSame( '2020-01-01 00:00:00', $quote['updated_gmt'] );
	}

	public function test_compare_and_set_status_moves_twice_in_one_second() {
		$id = $this->repository->create( $this->quote(), array() );
		$this->set_raw( $id, array( 'updated_gmt' => '2020-01-01 00:00:00' ) );
		$this->assertTrue( $this->repository->compare_and_set_status( $id, 'new', 'sent' ) );
		$this->assertTrue( $this->repository->compare_and_set_status( $id, 'sent', 'paid' ) );
		$this->assertFalse( $this->repository->compare_and_set_status( $id, 'sent', 'paid' ) );
		$this->assertSame( 'paid', $this->repository->get( $id )['status'] );
	}

	public function test_ids_by_email_finds_a_mixed_case_address() {
		$id = $this->repository->create( $this->quote( array( 'email' => 'Ana@Example.com' ) ), array() );
		$this->assertSame( array( $id ), $this->repository->ids_by_email( 'ana@example.com', 10, 0 ) );
	}

	public function test_totals_sums_priced_quotes_and_is_null_with_an_unpriced_line_in_one_query() {
		global $wpdb;
		$priced   = $this->repository->create( $this->quote(), array( $this->line( 7, 2 ) + array( 'unit_price' => '12.50' ), $this->line( 8 ) + array( 'unit_price' => '3.00' ) ) );
		$unpriced = $this->repository->create( $this->quote(), array( $this->line( 7, 2 ) + array( 'unit_price' => '12.50' ), $this->line( 8 ) ) );
		$empty    = $this->repository->create( $this->quote(), array() );

		$before = $wpdb->num_queries;
		$totals = $this->repository->totals( array( $priced, $unpriced, $empty ) );
		$this->assertSame( 1, $wpdb->num_queries - $before );

		$this->assertSame( 28.0, (float) $totals[ $priced ] );
		$this->assertNull( $totals[ $unpriced ] );
		$this->assertNull( $totals[ $empty ] );
		$this->assertSame( array(), $this->repository->totals( array() ) );
	}

	public function test_stale_ids_returns_quotes_before_the_cut_off_oldest_change_first() {
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $this->repository->create( $this->quote(), array( $this->line( 7 ) ) );
		}
		$this->set_raw( $ids[0], array( 'updated_gmt' => '2020-03-01 00:00:00' ) );
		$this->set_raw( $ids[1], array( 'updated_gmt' => '2020-01-01 00:00:00' ) );
		$this->set_raw( $ids[2], array( 'updated_gmt' => '2020-03-01 00:00:00' ) );
		$this->set_raw( $ids[3], array( 'updated_gmt' => '2021-01-01 00:00:00' ) );
		$this->set_raw( $ids[4], array( 'updated_gmt' => '2020-06-01 00:00:00' ) );

		$this->assertSame( array( $ids[1], $ids[0], $ids[2], $ids[4] ), $this->repository->stale_ids( '2021-01-01 00:00:00', 10 ) );
		$this->assertSame( array( $ids[1], $ids[0] ), $this->repository->stale_ids( '2021-01-01 00:00:00', 2 ) );
		$this->assertSame( array(), $this->repository->stale_ids( '2020-01-01 00:00:00', 10 ) );
	}
}
