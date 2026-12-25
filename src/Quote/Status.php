<?php
/**
 * The quote status moves and who may make each (SPEC §9, F4 to F6, Must never 4 and 11).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Quote;

use WP_Error;

/**
 * Decides whether a quote may move between statuses. Repository writes the move; nothing here sends email or handles orders.
 */
class Status {

	const NEW      = 'new';
	const SENT     = 'sent';
	const ACCEPTED = 'accepted';
	const PAID     = 'paid';
	const DECLINED = 'declined';
	const CLOSED   = 'closed';
	const EXPIRED  = 'expired';

	const STORE   = 'store';
	const SHOPPER = 'shopper';
	const SYSTEM  = 'system';

	const ALL      = array( self::NEW, self::SENT, self::ACCEPTED, self::PAID, self::DECLINED, self::CLOSED, self::EXPIRED );
	const FINISHED = array( self::PAID, self::DECLINED, self::CLOSED, self::EXPIRED );

	/**
	 * The only allowed moves: from => to => the actor that may make it. Anything not listed is refused.
	 * An accepted quote is never edited, declined or closed by the store; the order-cancel hook closes it.
	 */
	const MOVES = array(
		self::NEW      => array(
			self::SENT     => self::STORE,
			self::DECLINED => self::STORE,
			self::CLOSED   => self::STORE,
		),
		self::SENT     => array(
			self::SENT     => self::STORE,
			self::ACCEPTED => self::SHOPPER,
			self::DECLINED => self::STORE,
			self::CLOSED   => self::STORE,
			self::EXPIRED  => self::SYSTEM,
		),
		self::ACCEPTED => array(
			self::PAID    => self::SYSTEM,
			self::EXPIRED => self::SYSTEM,
			self::CLOSED  => self::SYSTEM,
		),
	);

	/**
	 * The translated word for a status.
	 *
	 * @param string $slug One of ALL.
	 */
	public static function label( string $slug ): string {
		$labels = array(
			self::NEW      => __( 'New', 'performant-request-a-quote' ),
			self::SENT     => __( 'Sent', 'performant-request-a-quote' ),
			self::ACCEPTED => __( 'Accepted', 'performant-request-a-quote' ),
			self::PAID     => __( 'Paid', 'performant-request-a-quote' ),
			self::DECLINED => __( 'Declined', 'performant-request-a-quote' ),
			self::CLOSED   => __( 'Closed', 'performant-request-a-quote' ),
			self::EXPIRED  => __( 'Expired', 'performant-request-a-quote' ),
		);
		return $labels[ $slug ] ?? $slug;
	}

	/**
	 * Whether this actor may move a quote from one status to another.
	 *
	 * @param string $from  Current status.
	 * @param string $to    New status.
	 * @param string $actor STORE, SHOPPER or SYSTEM.
	 */
	public static function can( string $from, string $to, string $actor ): bool {
		return ( self::MOVES[ $from ][ $to ] ?? null ) === $actor;
	}

	/**
	 * Move a quote to a new status if the move is allowed for this actor.
	 *
	 * The write is a compare-and-set on the status read here, so two requests cannot both make the move.
	 *
	 * @param int                 $id     Quote id.
	 * @param string              $to     New status.
	 * @param string              $actor  STORE, SHOPPER or SYSTEM.
	 * @param array<string,mixed> $fields Other columns to write with the move (e.g. a new token hash).
	 * @return true|WP_Error
	 */
	public static function move( int $id, string $to, string $actor, array $fields = array() ) {
		// manage_woocommerce is the store capability WooCommerce registers; it is the gate for every store move (Must never 11).
		if ( self::STORE === $actor && ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Registered by WooCommerce.
			return new WP_Error( 'perfquote_forbidden', __( 'Sorry, you are not allowed to change quotes.', 'performant-request-a-quote' ) );
		}
		$repository = new Repository();
		$quote      = $repository->get( $id );
		if ( null === $quote ) {
			return new WP_Error( 'perfquote_not_found', __( 'This quote does not exist.', 'performant-request-a-quote' ) );
		}
		$from = (string) $quote['status'];
		if ( ! self::can( $from, $to, $actor ) ) {
			return new WP_Error(
				'perfquote_bad_move',
				sprintf(
					/* translators: 1: the quote's current status (a word such as "Sent"), 2: the status it was asked to move to. */
					__( 'A %1$s quote can\'t be changed to %2$s.', 'performant-request-a-quote' ),
					self::label( $from ),
					self::label( $to )
				)
			);
		}
		if ( ! $repository->compare_and_set_status( $id, $from, $to, $fields ) ) {
			return new WP_Error( 'perfquote_changed', __( 'This quote was changed by someone else. Reload and try again.', 'performant-request-a-quote' ) );
		}
		return true;
	}
}
