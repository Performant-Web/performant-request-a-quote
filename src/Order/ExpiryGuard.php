<?php
/**
 * Expiry: refuses payment of an expired quote order, moves the quote with its order, runs the daily expiry
 * (SPEC §9 Order\ExpiryGuard, F6, Must never 4).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Order;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\Status;
use WC_Order;

/**
 * Pay-time refusal, the quote following its order, and the daily run on perfquote_daily.
 */
final class ExpiryGuard {

	const BATCH  = 200;
	const BUDGET = 20.0;
	const RESUME = 60;

	/**
	 * Set while this class cancels an order, so the cancel hook doesn't close the quote.
	 *
	 * @var bool
	 */
	private static bool $expiring = false;

	/**
	 * The quote repository.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * Seconds one daily run may take once it has done a batch.
	 *
	 * @var float
	 */
	private float $budget;

	/**
	 * Constructor.
	 *
	 * @param Repository $repository The quote repository.
	 * @param float      $budget     Seconds a run may take.
	 */
	public function __construct( Repository $repository, float $budget = self::BUDGET ) {
		$this->repository = $repository;
		$this->budget     = $budget;
	}

	/**
	 * Hook it up.
	 */
	public static function register(): void {
		$guard = new self( new Repository() );
		add_filter( 'woocommerce_valid_order_statuses_for_payment', array( $guard, 'valid_statuses' ), PHP_INT_MAX, 2 ); // Last: WooCommerce Blocks adds checkout-draft to this list.
		add_action( 'before_woocommerce_pay', array( $guard, 'pay_page_notice' ) );
		add_action( 'woocommerce_before_pay_action', array( $guard, 'refuse_pay_action' ) );
		add_action( 'woocommerce_payment_complete', array( $guard, 'on_paid' ) );
		add_action( 'woocommerce_order_status_processing', array( $guard, 'on_paid' ) );
		add_action( 'woocommerce_order_status_completed', array( $guard, 'on_paid' ) );
		add_action( 'woocommerce_order_status_cancelled', array( $guard, 'on_cancelled' ) );
		add_action( Lifecycle::EVENT, array( $guard, 'run' ) );
	}

	/**
	 * Whether an order came from a quote and its time has passed.
	 *
	 * @param mixed $order The order.
	 */
	public function is_expired( $order ): bool {
		if ( ! $order instanceof WC_Order || ! (int) $order->get_meta( '_perfquote_quote_id' ) ) {
			return false;
		}
		$expires = (int) $order->get_meta( '_perfquote_expires' );
		return $expires > 0 && time() >= $expires;
	}

	/**
	 * No status can be paid for once the quote has expired.
	 *
	 * @param string[] $statuses Statuses that can be paid.
	 * @param mixed    $order    The order.
	 * @return string[]
	 */
	public function valid_statuses( $statuses, $order = null ) {
		return $this->is_expired( $order ) ? array() : $statuses;
	}

	/**
	 * Say so on the order-pay page.
	 */
	public function pay_page_notice(): void {
		global $wp;
		$order = wc_get_order( absint( $wp->query_vars['order-pay'] ?? 0 ) );
		if ( $this->is_expired( $order ) ) {
			wc_print_notice( __( 'This quote has expired', 'performant-request-a-quote' ), 'error' );
		}
	}

	/**
	 * A pay form opened before expiry and submitted after it: refuse before any gateway is loaded.
	 *
	 * @param WC_Order $order The order.
	 */
	public function refuse_pay_action( $order ): void {
		if ( ! $this->is_expired( $order ) ) {
			return;
		}
		wc_add_notice( __( 'This quote has expired', 'performant-request-a-quote' ), 'error' );
		wp_safe_redirect( $order->get_checkout_payment_url() );
		exit;
	}

	/**
	 * The order was paid: Accepted becomes Paid. A late payment on an Expired quote is flagged.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_paid( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		$quote = $this->quote_of( $order );
		if ( ! $quote ) {
			return;
		}
		if ( 'accepted' === $quote['status'] ) {
			Status::move( (int) $quote['id'], Status::PAID, Status::SYSTEM );
		} elseif ( 'expired' === $quote['status'] ) {
			/* translators: %d: order number. */
			$this->repository->update( (int) $quote['id'], array( 'last_error' => sprintf( __( 'Paid after expiry: check order #%d.', 'performant-request-a-quote' ), (int) $order_id ) ) );
		}
	}

	/**
	 * The store cancelled the order: Accepted becomes Closed.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_cancelled( $order_id ): void {
		if ( self::$expiring ) {
			return;
		}
		$quote = $this->quote_of( wc_get_order( (int) $order_id ) );
		if ( $quote && 'accepted' === $quote['status'] ) {
			Status::move( (int) $quote['id'], Status::CLOSED, Status::SYSTEM );
		}
	}

	/**
	 * The daily run: expire what is due, in batches, and resume later when time runs out.
	 */
	public function run(): void {
		$start   = microtime( true );
		$skipped = array();
		do {
			$due = $this->due( $skipped );
			foreach ( $due as $quote ) {
				if ( ! $this->expire( $quote ) ) {
					$skipped[] = (int) $quote['id'];
				}
			}
			$more = count( $due ) >= self::BATCH;
		} while ( $more && ( microtime( true ) - $start ) < $this->budget );
		if ( $more ) {
			wp_schedule_single_event( time() + self::RESUME, Lifecycle::EVENT );
		}
	}

	/**
	 * A batch of due quotes, leaving out the ones this run has already passed over.
	 *
	 * @param int[] $skipped Quote ids left as they are.
	 * @return array<int,array<string,mixed>>
	 */
	private function due( array $skipped ): array {
		$rows = $this->repository->due_to_expire( gmdate( 'Y-m-d H:i:s' ), self::BATCH + count( $skipped ) );
		$rows = array_filter(
			$rows,
			static function ( array $row ) use ( $skipped ): bool {
				return ! in_array( (int) $row['id'], $skipped, true );
			}
		);
		return array_slice( array_values( $rows ), 0, self::BATCH );
	}

	/**
	 * Expire one quote.
	 *
	 * @param array<string,mixed> $quote The quote.
	 * @return bool Whether it moved on (false: left as it is).
	 */
	private function expire( array $quote ): bool {
		$id = (int) $quote['id'];
		if ( 'sent' === $quote['status'] ) {
			return true === Status::move( $id, Status::EXPIRED, Status::SYSTEM );
		}
		$order = $quote['order_id'] ? wc_get_order( (int) $quote['order_id'] ) : false;
		if ( ! $order instanceof WC_Order ) {
			return true === Status::move( $id, Status::EXPIRED, Status::SYSTEM );
		}
		$status = $order->get_status();
		if ( in_array( $status, array( 'pending', 'failed' ), true ) ) {
			self::$expiring = true;
			$order->update_status( 'cancelled', __( 'Quote expired before payment.', 'performant-request-a-quote' ) );
			self::$expiring = false;
			return true === Status::move( $id, Status::EXPIRED, Status::SYSTEM );
		}
		if ( in_array( $status, array( 'processing', 'completed' ), true ) ) {
			return true === Status::move( $id, Status::PAID, Status::SYSTEM );
		}
		if ( 'cancelled' === $status ) {
			return true === Status::move( $id, Status::CLOSED, Status::SYSTEM );
		}
		if ( 'on-hold' === $status ) {
			$this->repository->update( $id, array( 'last_error' => __( 'Order on hold after the quote expired: check the payment.', 'performant-request-a-quote' ) ) );
		}
		return false;
	}

	/**
	 * The quote an order came from.
	 *
	 * @param mixed $order The order.
	 * @return array<string,mixed>|null
	 */
	private function quote_of( $order ): ?array {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		$id = (int) $order->get_meta( '_perfquote_quote_id' );
		return $id ? $this->repository->get( $id ) : null;
	}
}
