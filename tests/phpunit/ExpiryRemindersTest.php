<?php
/**
 * Mail\ExpiryReminders: one reminder per quote version from the daily job (SPEC §9, F11).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Mail\ExpiryReminders;
use Performant\RequestAQuote\Order\Converter;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Settings;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WC_Order;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.Security -- Test setup on our own tables.

/**
 * Covers ExpiryReminders.
 */
class ExpiryRemindersTest extends WP_UnitTestCase {

	/**
	 * The repository.
	 *
	 * @var Repository
	 */
	private Repository $repo;

	/**
	 * Mails captured by pre_wp_mail.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $mails = array();

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		Lifecycle::install();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::lines_table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::quotes_table() );
		StoreFixture::tax( false );
		StoreFixture::seed();
		StoreFixture::reset_stock();
		Settings::save( array( 'reminder_days' => 3 ) );
		$this->repo  = new Repository();
		$this->mails = array();
		add_filter( 'pre_wp_mail', array( $this, 'capture' ), 10, 2 );
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'capture' ), 10 );
		parent::tear_down();
	}

	/**
	 * Capture a mail instead of sending it.
	 *
	 * @param mixed $pre  The short-circuit value.
	 * @param array $atts wp_mail arguments.
	 */
	public function capture( $pre, $atts ) {
		$this->mails[] = $atts;
		return true;
	}

	/**
	 * A quote expiring in some days.
	 *
	 * @param string $status Status.
	 * @param float  $days   Days until expiry.
	 */
	private function quote( string $status = 'sent', float $days = 2 ): int {
		$id = QuoteFixture::create( 1, 'new', array( 'email' => 'ada@example.com' ) );
		$this->repo->update(
			$id,
			array(
				'status'      => $status,
				'sent_gmt'    => gmdate( 'Y-m-d H:i:s', time() - 60 ),
				'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + (int) ( $days * DAY_IN_SECONDS ) ),
			)
		);
		return $id;
	}

	/**
	 * Run the job step.
	 */
	private function run_job(): void {
		( new ExpiryReminders( $this->repo ) )->run();
	}

	/**
	 * A quote accepted into a pending order, expiring in two days.
	 *
	 * @return array{0:int,1:WC_Order}
	 */
	private function accepted(): array {
		$id = QuoteFixture::create( 1, 'new', array( 'email' => 'ada@example.com' ) );
		foreach ( $this->repo->lines( $id ) as $line ) {
			$this->repo->update_lines( $id, array( $line['id'] => array( 'unit_price' => '12.50' ) ) );
		}
		$this->repo->update(
			$id,
			array(
				'status'      => 'sent',
				'sent_gmt'    => gmdate( 'Y-m-d H:i:s', time() - 60 ),
				'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS ),
			)
		);
		$address = StoreFixture::address( 'us' );
		$order   = ( new Converter( $this->repo ) )->convert( $id, $address, $address );
		$this->assertInstanceOf( WC_Order::class, $order );
		return array( $id, $order );
	}

	public function test_a_sent_quote_is_reminded_once_without_a_token() {
		$id    = $this->quote();
		$fired = 0;
		add_action(
			'perfquote_reminder_sent',
			function () use ( &$fired ) {
				++$fired;
			}
		);

		$this->run_job();
		$this->run_job();

		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'ada@example.com', (string) ( (array) $this->mails[0]['to'] )[0] );
		$this->assertStringNotContainsString( 'perfquote=', (string) $this->mails[0]['message'] );
		$this->assertNotEmpty( $this->repo->get( $id )['reminded'] );
		$this->assertSame( 1, $fired );
	}

	public function test_only_quotes_expiring_within_the_reminder_days_and_once() {
		$id = $this->quote( 'sent', 5 );
		$this->run_job();
		$this->assertCount( 0, $this->mails );

		Settings::save( array( 'reminder_days' => 7 ) );
		$this->run_job();
		$this->assertCount( 1, $this->mails );

		Settings::save( array( 'reminder_days' => 3 ) );
		$this->repo->update( $id, array( 'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
		Settings::save( array( 'reminder_days' => 7 ) );
		$this->run_job();
		$this->assertCount( 1, $this->mails );
	}

	public function test_an_accepted_quote_with_a_pending_order_gets_the_pay_link() {
		list( $id, $order ) = $this->accepted();

		$this->run_job();

		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'order-pay', (string) $this->mails[0]['message'] );
		$this->assertStringContainsString( $order->get_checkout_payment_url(), html_entity_decode( (string) $this->mails[0]['message'] ) );
		$this->assertNotEmpty( $this->repo->get( $id )['reminded'] );
	}

	public function test_an_accepted_quote_whose_order_is_not_pending_gets_none() {
		foreach ( array( 'processing', 'completed', 'cancelled', 'refunded' ) as $status ) {
			list( , $order ) = $this->accepted();
			$order->set_status( $status );
			$order->save();
		}
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Lifecycle::quotes_table() . " SET status = 'accepted'" );

		$this->run_job();

		$this->assertCount( 0, $this->mails );
	}

	public function test_finished_erased_and_past_quotes_get_none() {
		foreach ( array( 'paid', 'declined', 'closed', 'expired' ) as $status ) {
			$this->quote( $status );
		}
		$erased = $this->quote();
		$this->repo->update( $erased, array( 'email' => wp_privacy_anonymize_data( 'email' ) ) );
		$this->quote( 'sent', -1 );

		$this->run_job();

		$this->assertCount( 0, $this->mails );
	}

	public function test_a_quote_sent_again_is_reminded_again() {
		$id = $this->quote();
		$this->run_job();
		$this->repo->update(
			$id,
			array(
				'sent_gmt' => gmdate( 'Y-m-d H:i:s' ),
				'reminded' => null,
			)
		);
		$this->run_job();

		$this->assertCount( 2, $this->mails );
	}

	public function test_a_stale_row_sends_nothing() {
		$id    = $this->quote();
		$stale = $this->repo->get( $id );
		$this->repo->update( $id, array( 'sent_gmt' => gmdate( 'Y-m-d H:i:s', time() - 5 ) ) );
		$reminders = new ExpiryReminders( $this->repo );

		$this->assertFalse( $reminders->remind( $stale ) );

		list( $qid, $order ) = $this->accepted();
		$row                 = $this->repo->get( $qid );
		$order->set_status( 'processing' );
		$order->save();
		$this->assertFalse( $reminders->remind( $row ) );
		$this->assertCount( 0, $this->mails );
	}

	public function test_no_days_or_an_unmigrated_table_does_nothing() {
		global $wpdb;
		$this->quote();
		Settings::save( array( 'reminder_days' => 0 ) );
		$before = $wpdb->num_queries;
		$this->run_job();
		$this->assertSame( $before, $wpdb->num_queries );

		Settings::save( array( 'reminder_days' => 3 ) );
		update_option( 'perfquote_db_version', 1 );
		$this->run_job();
		$this->assertCount( 0, $this->mails );
		update_option( 'perfquote_db_version', 2 );
	}

	public function test_a_failed_send_is_recorded_and_tried_again() {
		$id = $this->quote();
		remove_filter( 'pre_wp_mail', array( $this, 'capture' ), 10 );
		add_filter( 'pre_wp_mail', '__return_false' );

		$this->run_job();

		$this->assertStringStartsWith( 'Reminder not sent:', (string) $this->repo->get( $id )['last_error'] );
		$this->assertEmpty( $this->repo->get( $id )['reminded'] );

		remove_filter( 'pre_wp_mail', '__return_false' );
		add_filter( 'pre_wp_mail', array( $this, 'capture' ), 10, 2 );
		$this->run_job();

		$this->assertCount( 1, $this->mails );
		$this->assertEmpty( $this->repo->get( $id )['last_error'] );
	}

	public function test_five_thousand_quotes_go_out_two_hundred_a_run() {
		global $wpdb;
		$table  = Lifecycle::quotes_table();
		$expiry = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		for ( $from = 0; $from < 5000; $from += 500 ) {
			$values = array();
			for ( $i = $from; $i < $from + 500; $i++ ) {
				$values[] = $wpdb->prepare( "('sent',%s,%s,%s,%s,%s,'USD',%s)", "N{$i}", "n{$i}@example.com", $expiry, $expiry, $expiry, $expiry );
			}
			$wpdb->query( "INSERT INTO {$table} (status,name,email,created_gmt,updated_gmt,sent_gmt,currency,expires_gmt) VALUES " . implode( ',', $values ) );
		}
		$selects = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$selects ) {
				if ( false !== strpos( $sql, 'reminded IS NULL' ) ) {
					++$selects;
				}
				return $sql;
			}
		);
		$this->run_job();
		$this->assertCount( 200, $this->mails );
		$this->assertSame( 1, $selects );
		$next = wp_next_scheduled( Lifecycle::EVENT );
		$this->assertEqualsWithDelta( time() + ExpiryReminders::RESUME, $next, 5 );

		$runs = 1;
		while ( $runs < 40 && ! isset( $this->mails[4999] ) ) {
			$this->run_job();
			++$runs;
		}
		$this->assertCount( 5000, $this->mails );
		$to = array_map( static fn( $m ) => (string) ( (array) $m['to'] )[0], $this->mails );
		$this->assertCount( 5000, array_unique( $to ) );
	}
}
