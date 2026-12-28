<?php
/**
 * Request\FormHandler: validate, spam checks, store, perfquote_request_created (SPEC §9, F2, §10, §12).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Mail\QuoteEmails;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Request\FormHandler;
use Performant\RequestAQuote\Request\SpamGuard;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test setup on our own tables.

/**
 * Covers SPEC F2 "Send the request" and §10 "Sending a request".
 */
class RequestTest extends WP_UnitTestCase {

	/**
	 * Store fixture ids.
	 *
	 * @var array<string,mixed>
	 */
	private $ids;

	/**
	 * Quote ids passed to perfquote_request_created.
	 *
	 * @var int[]
	 */
	private $created = array();

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		global $wpdb;
		Lifecycle::install();
		$wpdb->query( 'DELETE FROM ' . Lifecycle::lines_table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::quotes_table() );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%perfquote\\_rl\\_%'" );
		wp_cache_flush();
		$this->ids     = StoreFixture::seed();
		$this->created = array();
		add_action(
			'perfquote_request_created',
			function ( $id ) {
				$this->created[] = $id;
			}
		);
	}

	private function handler( ?Repository $repository = null ): FormHandler {
		return new FormHandler( $repository ? $repository : new Repository(), new SpamGuard() );
	}

	private function input( array $fields = array() ): array {
		return $fields + array(
			'name'       => 'Ada Lovelace',
			'email'      => 'ada@example.com',
			'note'       => 'Delivery in May, please.',
			'form_token' => ( new SpamGuard() )->issue_token( time() - 10 ),
			'lines'      => $this->three_lines(),
		);
	}

	private function three_lines(): array {
		return array(
			array(
				'product_id' => $this->ids['simple'],
				'quantity'   => 2,
			),
			array(
				'product_id'   => $this->ids['variable'],
				'variation_id' => $this->ids['variations']['S'],
				'quantity'     => 1,
			),
			array(
				'product_id'   => $this->ids['variable'],
				'variation_id' => $this->ids['variations']['M'],
				'quantity'     => 3,
			),
		);
	}

	private function quote_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::quotes_table() );
	}

	public function test_three_lines_store_one_new_quote_with_name_snapshots() {
		$result = $this->handler()->handle( $this->input(), '1.2.3.4' );

		$this->assertSame( 'sent', $result['status'] );
		$this->assertSame( 'Request sent', $result['message'] );
		$this->assertSame( array(), $result['dropped'] );
		$this->assertCount( 1, $this->created );
		$repository = new Repository();
		$quote      = $repository->get( $this->created[0] );
		$this->assertSame( 'new', $quote['status'] );
		$this->assertSame( 'ada@example.com', $quote['email'] );
		$this->assertSame( get_woocommerce_currency(), $quote['currency'] );
		$lines = $repository->lines( $this->created[0] );
		$this->assertCount( 3, $lines );
		$this->assertSame( wc_get_product( $this->ids['simple'] )->get_name(), $lines[0]['name'] );
		$this->assertSame( wc_get_product( $this->ids['variations']['M'] )->get_name(), $lines[2]['name'] );
		$this->assertSame( 3, $lines[2]['quantity'] );
		$this->assertNull( $lines[0]['unit_price'] );
		$this->assertNull( $lines[0]['stock_snapshot'] );
	}

	public function test_empty_lines_store_nothing() {
		$result = $this->handler()->handle( $this->input( array( 'lines' => array() ) ), '' );
		$this->assertSame( 'empty', $result['status'] );
		$this->assertSame( 'Your quote list is empty.', $result['message'] );
		$this->assertSame( 0, $this->quote_count() );
		$this->assertSame( array(), $this->created );
	}

	public function test_html_in_the_name_is_stored_as_text() {
		$this->handler()->handle( $this->input( array( 'name' => '<b>Bo</b><script>x</script>' ) ), '' );
		$quote = ( new Repository() )->get( $this->created[0] );
		$this->assertSame( sanitize_text_field( '<b>Bo</b><script>x</script>' ), $quote['name'] );
		$this->assertStringNotContainsString( '<', $quote['name'] );
	}

	public function test_unavailable_products_are_dropped() {
		$private = self::factory()->post->create(
			array(
				'post_type'   => 'product',
				'post_status' => 'private',
				'post_title'  => 'Hidden widget',
			)
		);
		$deleted = self::factory()->post->create( array( 'post_type' => 'product' ) );
		wp_delete_post( $deleted, true );
		$other_variable = new \WC_Product_Variable();
		$other_variable->save();
		$lines   = $this->three_lines();
		$lines[] = array( 'product_id' => $private );
		$lines[] = array( 'product_id' => $deleted );
		$lines[] = array( 'product_id' => $this->ids['variable'] );
		$lines[] = array(
			'product_id'   => $other_variable->get_id(),
			'variation_id' => $this->ids['variations']['S'],
		);

		$result = $this->handler()->handle( $this->input( array( 'lines' => $lines ) ), '' );

		$this->assertSame( 'sent', $result['status'] );
		$this->assertEqualsCanonicalizing( array( $private, $deleted, $this->ids['variable'], $other_variable->get_id() ), $result['dropped'] );
		$this->assertStringContainsString( 'Hidden widget is no longer available', $result['message'] );
		$this->assertStringContainsString( 'A product is no longer available', $result['message'] );
		$this->assertCount( 3, ( new Repository() )->lines( $this->created[0] ) );
	}

	public function test_every_spam_refusal_stores_nothing() {
		$guard = new SpamGuard();
		$cases = array(
			'honeypot'  => array( $guard->honeypot_name() => 'http://spam.example' ),
			'too fast'  => array( 'form_token' => $guard->issue_token( time() ) ),
			'bad token' => array( 'form_token' => 'nope' ),
		);
		foreach ( $cases as $name => $fields ) {
			$result = $this->handler()->handle( $this->input( $fields ), '' );
			$this->assertSame( 'refused', $result['status'], $name );
			$this->assertSame( 'Your request could not be sent. Please try again in a few minutes.', $result['message'], $name );
		}
		for ( $i = 0; $i < SpamGuard::LIMIT; $i++ ) {
			$guard->record( 'ada@example.com', '' );
		}
		$this->assertSame( 'refused', $this->handler()->handle( $this->input(), '' )['status'], 'rate limit' );
		$this->assertSame( 0, $this->quote_count() );
		$this->assertSame( array(), $this->created );
	}

	public function test_a_plus_tagged_mixed_case_email_is_stored_as_given_and_shares_its_rate_limit_key() {
		$mixed = 'Ann.Lee+Quotes@Example.com';
		$this->assertSame( 'sent', $this->handler()->handle( $this->input( array( 'email' => $mixed ) ), '' )['status'] );
		$this->assertSame( $mixed, ( new Repository() )->get( $this->created[0] )['email'] );

		$guard = new SpamGuard();
		$this->assertTrue( $guard->seen( 'ann.lee+quotes@example.com' ), 'lowercase tagged address shares the key' );
		$this->assertFalse( $guard->seen( 'ann.lee+other@example.com' ), 'a different tag is a different key' );

		for ( $i = 1; $i < SpamGuard::LIMIT; $i++ ) {
			$guard->record( 'ann.lee+quotes@example.com', '' );
		}
		$same      = $this->input(
			array(
				'email' => $mixed,
				'note'  => 'Another note',
			)
		);
		$other_tag = $this->input(
			array(
				'email' => 'ann.lee+other@example.com',
				'note'  => 'Another note',
			)
		);
		$this->assertSame( 'refused', $this->handler()->handle( $same, '' )['status'], 'same key, at the limit' );
		$this->assertSame( 'sent', $this->handler()->handle( $other_tag, '' )['status'], 'different tag' );
	}

	public function test_long_note_and_too_many_lines_are_invalid() {
		$result = $this->handler()->handle( $this->input( array( 'note' => str_repeat( 'a', 2001 ) ) ), '' );
		$this->assertSame( 'invalid', $result['status'] );
		$this->assertSame( 'note', $result['field'] );

		$lines = array();
		for ( $i = 1; $i <= 101; $i++ ) {
			$lines[] = array( 'product_id' => 100000 + $i );
		}
		$result = $this->handler()->handle( $this->input( array( 'lines' => $lines ) ), '' );
		$this->assertSame( 'invalid', $result['status'] );
		$this->assertSame( 'lines', $result['field'] );
		$this->assertSame( 'A quote request can have at most 100 products.', $result['message'] );

		$this->assertSame( 'name', $this->handler()->handle( $this->input( array( 'name' => ' ' ) ), '' )['field'] );
		$this->assertSame( 'email', $this->handler()->handle( $this->input( array( 'email' => 'not-an-email' ) ), '' )['field'] );
		$this->assertSame( 0, $this->quote_count() );
	}

	public function test_the_same_product_twice_is_merged() {
		$line   = array(
			'product_id' => $this->ids['simple'],
			'quantity'   => 2,
		);
		$result = $this->handler()->handle( $this->input( array( 'lines' => array( $line, array( 'quantity' => 5 ) + $line ) ) ), '' );
		$this->assertSame( 'sent', $result['status'] );
		$lines = ( new Repository() )->lines( $this->created[0] );
		$this->assertCount( 1, $lines );
		$this->assertSame( 7, $lines[0]['quantity'] );
	}

	public function test_a_double_click_stores_one_quote() {
		$input = $this->input();
		$this->assertSame( 'sent', $this->handler()->handle( $input, '' )['status'] );
		$this->assertSame( 'sent', $this->handler()->handle( $input, '' )['status'] );
		$this->assertSame( 1, $this->quote_count() );
		$this->assertCount( 1, $this->created );
	}

	public function test_full_when_at_the_cap_with_nothing_finished() {
		Lifecycle::set_state( 'full_since', null );
		$this->assertArrayNotHasKey( 'full_since', Lifecycle::state() );
		$capped = new Repository( 5 );
		for ( $i = 0; $i < 5; $i++ ) {
			$quote = array(
				'name'     => 'X',
				'email'    => "x$i@example.com",
				'currency' => 'USD',
			);
			$capped->create( $quote, array() );
		}
		$result = $this->handler( $capped )->handle( $this->input(), '' );
		$this->assertSame( 'full', $result['status'] );
		$this->assertSame( "This store can't take quote requests right now. Please contact the store directly.", $result['message'] );
		$this->assertSame( 5, $this->quote_count() );
		// FormHandler records the refusal for the Quotes screen (Problems::record_full).
		$this->assertNotEmpty( Lifecycle::state()['full_since'] ?? '' );
		$this->assertIsString( Lifecycle::state()['full_since'] );
	}

	public function test_a_dropped_table_gives_error_and_prints_nothing() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::quotes_table() );
		ob_start();
		$result = $this->handler()->handle( $this->input(), '' );
		$output = ob_get_clean();
		$this->assertSame( 'error', $result['status'] );
		$this->assertSame( 'Your request could not be saved. Please try again.', $result['message'] );
		$this->assertSame( '', $output );
		$this->assertSame( array(), $this->created );
	}

	public function test_schema_not_ready_gives_error_without_touching_our_tables() {
		update_option( 'perfquote_db_version', 0 );
		$queries = array();
		$record  = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $record );
		$result = $this->handler()->handle( $this->input(), '' );
		remove_filter( 'query', $record );
		$this->assertSame( 'error', $result['status'] );
		$this->assertSame( array(), preg_grep( '/perfquote_(quotes|lines)/', $queries ) );
	}

	public function test_a_three_line_request_makes_at_most_12_queries() {
		global $wpdb;
		$handler = $this->handler();
		$input   = $this->input();
		$ids     = array( $this->ids['simple'], $this->ids['variable'], $this->ids['variations']['S'], $this->ids['variations']['M'] );
		foreach ( $ids as $id ) {
			clean_post_cache( $id ); // Products not loaded yet, as on a fresh request.
		}
		// SPEC §10: the budget excludes mail delivery, so the store's email is not part of the count.
		remove_action( 'perfquote_request_created', array( QuoteEmails::class, 'on_request_created' ) );
		$before = $wpdb->num_queries;
		$start  = microtime( true );
		$result = $handler->handle( $input, '1.2.3.4' );
		$ms     = ( microtime( true ) - $start ) * 1000;
		$count  = $wpdb->num_queries - $before;
		add_action( 'perfquote_request_created', array( QuoteEmails::class, 'on_request_created' ), 10, 1 );
		fwrite( STDERR, sprintf( "\nSending a 3-line request: %d queries, %.1f ms\n", $count, $ms ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$this->assertSame( 'sent', $result['status'] );
		$this->assertLessThanOrEqual( 12, $count );
	}
}
