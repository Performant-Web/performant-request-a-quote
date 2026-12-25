<?php
/**
 * Order\ExpiryGuard: no payment after expiry, the quote follows its order, the daily run (SPEC §9, F6).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Order\Converter;
use Performant\RequestAQuote\Order\ExpiryGuard;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\Status;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WC_Order;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.Security -- Test setup on our own tables and the pay form's globals.

/**
 * Covers ExpiryGuard.
 */
class ExpiryGuardTest extends WP_UnitTestCase {

	/**
	 * Store fixture ids.
	 *
	 * @var array<string,mixed>
	 */
	private array $ids = array();

	/**
	 * The guard under test.
	 *
	 * @var ExpiryGuard
	 */
	private ExpiryGuard $guard;

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		Lifecycle::install();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::lines_table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::quotes_table() );
		StoreFixture::tax( false );
		$this->ids = StoreFixture::seed();
		StoreFixture::reset_stock();
		ExpiryGuard::register();
		$this->guard = new ExpiryGuard( new Repository() );
	}

	/**
	 * A sent quote, expiring in a day.
	 *
	 * @param string $status Status to leave it in.
	 */
	private function quote( string $status = 'sent' ): int {
		$id = QuoteFixture::create( 1, 'new' );
		( new Repository() )->update(
			$id,
			array(
				'status'      => $status,
				'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		return $id;
	}

	/**
	 * An order made by the Converter.
	 */
	private function order(): WC_Order {
		$repo = new Repository();
		$id   = QuoteFixture::create( 1, 'new' );
		foreach ( $repo->lines( $id ) as $line ) {
			$repo->update_lines( $id, array( $line['id'] => array( 'unit_price' => '12.50' ) ) );
		}
		$repo->update(
			$id,
			array(
				'status'      => 'sent',
				'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$address = StoreFixture::address( 'us' );
		$order   = ( new Converter( $repo ) )->convert( $id, $address, $address );
		$this->assertInstanceOf( WC_Order::class, $order, is_wp_error( $order ) ? $order->get_error_message() : '' );
		return $order;
	}

	/**
	 * Make an order's quote time pass.
	 *
	 * @param WC_Order $order The order.
	 */
	private function expire_order( WC_Order $order ): WC_Order {
		$order->update_meta_data( '_perfquote_expires', time() - 1 );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * The quote's status.
	 *
	 * @param int $id Quote id.
	 */
	private function status( int $id ): string {
		return ( new Repository() )->get( $id )['status'];
	}

	/**
	 * The statuses WooCommerce lets an order be paid in.
	 *
	 * @param WC_Order $order The order.
	 * @return string[]
	 */
	private function valid_statuses( WC_Order $order ): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		return apply_filters( 'woocommerce_valid_order_statuses_for_payment', array( 'pending', 'failed' ), $order );
	}

	public function test_before_expiry_the_order_can_be_paid() {
		$order = $this->order();
		$this->assertTrue( $order->needs_payment() );
		$this->assertContains( 'pending', $this->valid_statuses( $order ) );
	}

	public function test_after_expiry_no_status_can_be_paid() {
		$order = $this->expire_order( $this->order() );
		$this->assertFalse( $order->needs_payment() );
		$this->assertSame( array(), $this->valid_statuses( $order ) );
	}

	public function test_pay_action_calls_no_gateway_after_expiry() {
		$order = $this->expire_order( $this->order() );
		$spy   = new class() extends \WC_Payment_Gateway {
			/**
			 * Calls made.
			 *
			 * @var int
			 */
			public static int $calls = 0;

			public function __construct() {
				$this->id = 'perfquote_spy';
			}

			public function process_payment( $order_id ) {
				++self::$calls;
				return array( 'result' => 'failure' );
			}
		};
		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) use ( $spy ) {
				$gateways[] = $spy;
				return $gateways;
			}
		);
		global $wp;
		$nonce                             = wp_create_nonce( 'woocommerce-pay' );
		$level                             = ob_get_level();
		$wp->query_vars['order-pay']       = $order->get_id();
		$_GET['key']                       = $order->get_order_key();
		$_POST['woocommerce_pay']          = '1';
		$_POST['payment_method']           = 'perfquote_spy';
		$_REQUEST['woocommerce-pay-nonce'] = $nonce;
		$_POST['woocommerce-pay-nonce']    = $nonce;
		\WC_Form_Handler::pay_action();
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		$this->assertSame( 0, $spy::$calls );

		ob_start();
		\WC_Shortcode_Checkout::output( array() );
		$html = ob_get_clean();
		unset( $_GET['key'], $_POST['woocommerce_pay'], $_POST['payment_method'], $_POST['woocommerce-pay-nonce'], $_REQUEST['woocommerce-pay-nonce'] );
		$this->assertStringNotContainsString( 'payment_method', $html );
	}

	public function test_the_pay_page_says_the_quote_expired() {
		$order = $this->expire_order( $this->order() );
		global $wp;
		$wp->query_vars['order-pay'] = $order->get_id();
		ob_start();
		$this->guard->pay_page_notice();
		$this->assertStringContainsString( 'This quote has expired', ob_get_clean() );
	}

	public function test_an_order_without_a_quote_is_unaffected() {
		$order = wc_create_order( array( 'status' => 'pending' ) );
		$order->update_meta_data( '_perfquote_expires', time() - 100 );
		$order->save();
		$this->assertSame( array( 'pending' ), $this->guard->valid_statuses( array( 'pending' ), $order ) );
		$this->guard->on_paid( $order->get_id() );
		$this->guard->on_cancelled( $order->get_id() );
		$this->guard->refuse_pay_action( $order );
		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_payment_makes_the_quote_paid_and_cancelling_closes_it() {
		$order    = $this->order();
		$quote_id = (int) $order->get_meta( '_perfquote_quote_id' );
		$order->payment_complete();
		$this->assertSame( 'paid', $this->status( $quote_id ) );

		$other    = $this->order();
		$other_id = (int) $other->get_meta( '_perfquote_quote_id' );
		$other->update_status( 'cancelled' );
		$this->assertSame( 'closed', $this->status( $other_id ) );
	}

	public function test_a_late_payment_on_an_expired_quote_is_flagged() {
		$order    = $this->order();
		$quote_id = (int) $order->get_meta( '_perfquote_quote_id' );
		Status::move( $quote_id, 'expired', Status::SYSTEM );
		$order->payment_complete();
		$quote = ( new Repository() )->get( $quote_id );
		$this->assertSame( 'expired', $quote['status'] );
		$this->assertSame( 'Paid after expiry: check order #' . $order->get_id() . '.', $quote['last_error'] );
	}

	public function test_the_daily_run() {
		$repo = new Repository();
		$past = gmdate( 'Y-m-d H:i:s', time() - 60 );

		$sent = $this->quote();
		$repo->update( $sent, array( 'expires_gmt' => $past ) );

		$pending = $this->order();
		$item    = array_values( $pending->get_items() )[0];
		$pid     = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
		wc_update_product_stock( wc_get_product( $pid ), 10 );
		wc_reduce_stock_levels( $pending );
		$pending->get_data_store()->set_stock_reduced( $pending->get_id(), true );
		$this->assertSame( 10 - $item->get_quantity(), wc_get_product( $pid )->get_stock_quantity() );
		$pending_quote = (int) $pending->get_meta( '_perfquote_quote_id' );
		$repo->update( $pending_quote, array( 'expires_gmt' => $past ) );

		$hold       = $this->order();
		$hold_quote = (int) $hold->get_meta( '_perfquote_quote_id' );
		$hold->update_status( 'on-hold' );
		$repo->update( $hold_quote, array( 'expires_gmt' => $past ) );

		// The on-hold order may take stock of the same product.
		$before = (int) wc_get_product( $pid )->get_stock_quantity();
		$this->guard->run();

		$this->assertSame( 'expired', $this->status( $sent ) );
		$this->assertSame( 'cancelled', wc_get_order( $pending->get_id() )->get_status() );
		$this->assertSame( 'expired', $this->status( $pending_quote ) );
		$this->assertSame( $before + $item->get_quantity(), wc_get_product( $pid )->get_stock_quantity() );
		$this->assertSame( 'accepted', $this->status( $hold_quote ) );
		$this->assertSame( 'on-hold', wc_get_order( $hold->get_id() )->get_status() );
		$this->assertStringContainsString( 'on hold', $repo->get( $hold_quote )['last_error'] );
	}

	public function test_five_thousand_expired_quotes_finish_in_batches() {
		global $wpdb;
		$table = Lifecycle::quotes_table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$past  = gmdate( 'Y-m-d H:i:s', time() - 60 );
		for ( $i = 0; $i < 25; $i++ ) {
			$values = array();
			for ( $j = 0; $j < 200; $j++ ) {
				$values[] = $wpdb->prepare( "('sent','Bulk','bulk@example.com','USD',%s,%s,%s)", $now, $now, $past );
			}
			$wpdb->query( "INSERT INTO {$table} (status,name,email,currency,created_gmt,updated_gmt,expires_gmt) VALUES " . implode( ',', $values ) );
		}
		$guard = new ExpiryGuard( new Repository( 100000 ), 0.0 );
		$left  = static function () use ( $wpdb, $table ): int {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status='sent'" );
		};
		$this->assertSame( 5000, $left() );

		$guard->run();
		$this->assertSame( 4800, $left() );
		$this->assertSame( 1, $this->resume_events() );

		for ( $i = 0; $i < 30; $i++ ) {
			$guard->run();
		}
		$this->assertSame( 0, $left() );
		$this->assertSame( 5000, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status='expired'" ) );
		$this->assertSame( 1, $this->resume_events() );
	}

	/**
	 * Single events waiting for the daily hook.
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
