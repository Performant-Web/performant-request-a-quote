<?php
/**
 * Expiry reminders: the daily job's step that sends one reminder per quote version (SPEC §9 Mail\ExpiryReminders, F11).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Mail;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Settings;
use WC_Order;

/**
 * Runs on perfquote_daily after Order\ExpiryGuard, so what is due to expire has already expired.
 */
final class ExpiryReminders {

	const BATCH  = 200;
	const BUDGET = 20.0;
	const RESUME = 60;

	/**
	 * The quote repository.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * Seconds a run may take.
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
	 * Hook it up: nothing runs on a page load.
	 */
	public static function register(): void {
		add_action( Lifecycle::EVENT, array( new self( new Repository() ), 'run' ), 20 );
	}

	/**
	 * The daily step: one batch of reminders, resumed a minute later when more may be due.
	 */
	public function run(): void {
		$days = Settings::reminder_days();
		if ( $days < 1 || ! Lifecycle::reminders_ready() ) {
			return;
		}
		$until   = gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS );
		$stop    = microtime( true ) + $this->budget;
		$skipped = array();
		$sent    = 0;
		$more    = false;
		do {
			$limit = self::BATCH + count( $skipped );
			$rows  = $this->repository->due_for_reminder( gmdate( 'Y-m-d H:i:s' ), $until, $limit );
			$more  = count( $rows ) >= $limit;
			foreach ( $rows as $row ) {
				if ( in_array( (int) $row['id'], $skipped, true ) ) {
					continue;
				}
				if ( $sent >= self::BATCH || microtime( true ) >= $stop ) {
					$more = true;
					break 2;
				}
				if ( $this->remind( $row ) ) {
					++$sent;
				} else {
					$skipped[] = (int) $row['id'];
				}
			}
		} while ( $more && $sent < self::BATCH );
		if ( $more || $sent >= self::BATCH ) {
			$this->resume();
		}
	}

	/**
	 * Run again in a minute, unless a run is already due that soon.
	 */
	private function resume(): void {
		$next = wp_next_scheduled( Lifecycle::EVENT );
		if ( ! $next || time() + self::RESUME < $next ) {
			wp_schedule_single_event( time() + self::RESUME, Lifecycle::EVENT );
		}
	}

	/**
	 * Whether the stored quote was sent at the time the batch row says (the same version).
	 *
	 * @param array<string,mixed> $quote The stored quote.
	 * @param array<string,mixed> $row   The batch row.
	 */
	private function same_version( array $quote, array $row ): bool {
		return (string) ( $row['sent_gmt'] ?? '' ) === (string) $quote['sent_gmt'];
	}

	/**
	 * Remind one quote, if it is still what the batch read.
	 *
	 * @param array<string,mixed> $row The row the batch read.
	 * @return bool Whether a reminder went out.
	 */
	public function remind( array $row ): bool {
		$id    = (int) ( $row['id'] ?? 0 );
		$quote = $id ? $this->repository->get( $id ) : null;
		if ( ! $quote || ! in_array( $quote['status'], array( 'sent', 'accepted' ), true )
			|| ! empty( $quote['reminded'] ) || ! $this->same_version( $quote, $row ) ) {
			return false;
		}
		$email = (string) $quote['email'];
		if ( ! is_email( $email ) || wp_privacy_anonymize_data( 'email' ) === $email ) {
			return false;
		}
		$pay_url = '';
		if ( 'accepted' === $quote['status'] ) {
			$order = $quote['order_id'] ? wc_get_order( (int) $quote['order_id'] ) : false;
			if ( ! $order instanceof WC_Order || 'pending' !== $order->get_status() || ! $order->needs_payment() ) {
				return false;
			}
			$pay_url = $order->get_checkout_payment_url();
		}
		WC()->mailer(); // Loads WC_Email.
		if ( ! ( new ReminderEmail() )->trigger( $id, $pay_url ) ) {
			return false;
		}
		$this->repository->update( $id, array( 'reminded' => gmdate( 'Y-m-d H:i:s' ) ) );
		/**
		 * Fires after an expiry reminder was sent and recorded.
		 *
		 * @param int $quote_id Quote id.
		 */
		do_action( 'perfquote_reminder_sent', $id );
		return true;
	}
}
