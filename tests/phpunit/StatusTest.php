<?php
/**
 * Quote\Status: the seven statuses, the move table, who may make each move, race-safe moves (SPEC §9, F4 to F6).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\Status;
use WP_Error;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test setup and the race simulation use our own tables.

/**
 * Covers SPEC §9 Quote\Status. Must never 4 (no accept or pay again) and Must never 11 (store moves need manage_woocommerce).
 */
class StatusTest extends WP_UnitTestCase {

	/**
	 * The allowed moves, written out here independently of Status: from => to => actor.
	 *
	 * @var array<string,array<string,string>>
	 */
	const MOVES = array(
		'new'      => array(
			'sent'     => 'store',
			'declined' => 'store',
			'closed'   => 'store',
		),
		'sent'     => array(
			'sent'     => 'store',
			'accepted' => 'shopper',
			'declined' => 'store',
			'closed'   => 'store',
			'expired'  => 'system',
		),
		'accepted' => array(
			'paid'    => 'system',
			'expired' => 'system',
			'closed'  => 'system',
		),
	);

	const ACTORS = array( 'store', 'shopper', 'system' );

	public function set_up() {
		parent::set_up();
		global $wpdb;
		Lifecycle::install();
		$wpdb->query( 'DELETE FROM ' . Lifecycle::lines_table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::quotes_table() );
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Every (from, to, actor) triple over all statuses and all three actors.
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public function triples(): array {
		$cases = array();
		foreach ( Status::ALL as $from ) {
			foreach ( Status::ALL as $to ) {
				foreach ( self::ACTORS as $actor ) {
					$cases[ "$from>$to:$actor" ] = array( $from, $to, $actor );
				}
			}
		}
		return $cases;
	}

	/**
	 * Store a quote in the given status and return its id.
	 *
	 * @param string $status Status to set.
	 * @return int Quote id.
	 */
	private function quote_in( string $status ): int {
		$repository = new Repository();
		$id         = $repository->create(
			array(
				'name'     => 'Grace Hopper',
				'email'    => 'grace@example.com',
				'currency' => 'USD',
			),
			array()
		);
		$this->assertIsInt( $id );
		if ( 'new' !== $status ) {
			$this->assertTrue( $repository->update( $id, array( 'status' => $status ) ) );
		}
		return $id;
	}

	/**
	 * The stored status of a quote.
	 *
	 * @param int $id Quote id.
	 * @return string Status slug.
	 */
	private function status_of( int $id ): string {
		$quote = ( new Repository() )->get( $id );
		return (string) $quote['status'];
	}

	/**
	 * Log in a user who has the WooCommerce store capability.
	 */
	private function log_in_shop_manager(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user    = new \WP_User( $user_id );
		$user->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user_id );
	}

	/**
	 * Users without the store capability, and a logged-out visitor.
	 *
	 * @return array<string,array{0:?int}>
	 */
	public function not_store_users(): array {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$customer   = self::factory()->user->create( array( 'role' => 'customer' ) );
		return array(
			'subscriber' => array( $subscriber ),
			'customer'   => array( $customer ),
			'logged out' => array( null ),
		);
	}

	/**
	 * Finished or paid quotes that must never be accepted or paid again.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public function finished_or_paid_quotes(): array {
		return array(
			'expired to accepted'  => array( 'expired', 'accepted' ),
			'declined to accepted' => array( 'declined', 'accepted' ),
			'paid to accepted'     => array( 'paid', 'accepted' ),
			'paid to paid'         => array( 'paid', 'paid' ),
		);
	}

	/**
	 * Can() allows exactly the moves in the table, for the actor named there.
	 *
	 * @dataProvider triples
	 * @param string $from  Current status.
	 * @param string $to    New status.
	 * @param string $actor Actor.
	 */
	public function test_can_allows_exactly_the_move_table( string $from, string $to, string $actor ): void {
		$expected = ( self::MOVES[ $from ][ $to ] ?? null ) === $actor;
		$this->assertSame( $expected, Status::can( $from, $to, $actor ), "$from to $to as $actor" );
	}

	public function test_statuses_are_the_seven_in_order(): void {
		$this->assertSame( array( 'new', 'sent', 'accepted', 'paid', 'declined', 'closed', 'expired' ), Status::ALL );
	}

	public function test_every_status_has_a_word_label(): void {
		foreach ( Status::ALL as $slug ) {
			$label = Status::label( $slug );
			$this->assertNotSame( '', $label );
			$this->assertNotSame( $slug, $label, 'The label is a word, not the slug' );
		}
		$this->assertSame( 'Accepted', Status::label( 'accepted' ) );
	}

	public function test_finished_statuses_match_what_the_repository_purges(): void {
		$finished = Status::FINISHED;
		$purged   = Repository::FINISHED;
		sort( $finished );
		sort( $purged );
		$this->assertSame( $purged, $finished );
	}

	public function test_store_moves_new_to_sent_with_the_capability(): void {
		$id = $this->quote_in( 'new' );
		$this->log_in_shop_manager();
		$this->assertTrue( Status::move( $id, 'sent', 'store' ) );
		$this->assertSame( 'sent', $this->status_of( $id ) );
	}

	/**
	 * A store move without manage_woocommerce is forbidden and leaves the quote alone.
	 *
	 * @dataProvider not_store_users
	 * @param int|null $user_id User to log in, or null for a logged-out visitor.
	 */
	public function test_store_move_without_the_capability_is_forbidden( ?int $user_id ): void {
		$id = $this->quote_in( 'new' );
		wp_set_current_user( $user_id ?? 0 );
		$result = Status::move( $id, 'sent', 'store' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfquote_forbidden', $result->get_error_code() );
		$this->assertSame( 'new', $this->status_of( $id ) );
	}

	/**
	 * Finished or paid quotes refuse accept and pay, even from a store user.
	 *
	 * @dataProvider finished_or_paid_quotes
	 * @param string $from Current status.
	 * @param string $to   Status the move asks for.
	 */
	public function test_finished_quotes_cannot_be_accepted_or_paid_again( string $from, string $to ): void {
		$id = $this->quote_in( $from );
		$this->log_in_shop_manager();
		$result = Status::move( $id, $to, 'system' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfquote_bad_move', $result->get_error_code() );
		$this->assertSame( $from, $this->status_of( $id ) );
	}

	/**
	 * Two identical accept moves: the first wins, the second reads "accepted" and is refused.
	 */
	public function test_the_second_of_two_identical_moves_is_refused(): void {
		$id = $this->quote_in( 'sent' );
		$this->assertTrue( Status::move( $id, 'accepted', 'shopper' ) );
		$second = Status::move( $id, 'accepted', 'shopper' );
		$this->assertInstanceOf( WP_Error::class, $second );
		$this->assertSame( 'perfquote_bad_move', $second->get_error_code() );
		$this->assertSame( 'accepted', $this->status_of( $id ) );
	}

	/**
	 * Another request moves the quote between our read and our write; the compare-and-set loses.
	 */
	public function test_a_move_that_loses_a_race_reports_changed(): void {
		$id       = $this->quote_in( 'sent' );
		$table    = Lifecycle::quotes_table();
		$rivalled = false;
		add_filter(
			'query',
			static function ( $sql ) use ( $id, $table, &$rivalled ) {
				global $wpdb;
				// Just before our UPDATE runs, another request closes the quote.
				if ( ! $rivalled && 0 === strpos( $sql, "UPDATE `{$table}`" ) ) {
					$rivalled = true;
					$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'closed' WHERE id = %d", $id ) );
				}
				return $sql;
			}
		);

		$result = Status::move( $id, 'accepted', 'shopper' );

		$this->assertTrue( $rivalled, 'The race was not simulated' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfquote_changed', $result->get_error_code() );
		$this->assertSame( 'closed', $this->status_of( $id ) );
	}

	public function test_a_missing_quote_is_not_found(): void {
		$this->log_in_shop_manager();
		$result = Status::move( 999999, 'sent', 'store' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfquote_not_found', $result->get_error_code() );
	}
}
