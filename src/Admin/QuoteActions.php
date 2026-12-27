<?php
/**
 * The quote editor's admin-post actions: save, send (and send again), decline, close (SPEC F4, §9).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Admin;

use Performant\RequestAQuote\Accept\AcceptPage;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\Status;
use Performant\RequestAQuote\Quote\TokenService;

/**
 * Every action checks manage_woocommerce and the quote's nonce, then redirects back to the editor with a notice.
 * process() holds the rules and changes nothing unless every field is valid.
 */
class QuoteActions {

	const ACTIONS = array( 'perfquote_save', 'perfquote_send', 'perfquote_decline', 'perfquote_close' );

	/**
	 * Hook the four admin-post actions.
	 */
	public static function register(): void {
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_' . $action, array( self::class, 'handle' ) );
		}
	}

	/**
	 * The nonce action of one quote's forms.
	 *
	 * @param int $id Quote id.
	 */
	public static function nonce_action( int $id ): string {
		return 'perfquote_quote_' . $id;
	}

	/**
	 * The admin-post handler: capability, nonce, the work, a notice, back to the editor.
	 */
	public static function handle(): void {
		QuotesScreen::check_capability();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- check_admin_referer() below, before anything changes.
		$id     = isset( $_POST['quote'] ) ? absint( $_POST['quote'] ) : 0;
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		check_admin_referer( self::nonce_action( $id ) );
		$result = self::process( $action, $id, wp_unslash( $_POST ) );
		set_transient( 'perfquote_notice_' . get_current_user_id(), $result, MINUTE_IN_SECONDS );
		wp_safe_redirect( QuotesScreen::url( array( 'quote' => $id ) ), 303 );
		exit;
	}

	/**
	 * Take the notice set by the last action, once.
	 *
	 * @return array{ok:bool,message:string}|null
	 */
	public static function take_notice(): ?array {
		$key    = 'perfquote_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $notice ) || ! isset( $notice['message'] ) ) {
			return null;
		}
		return array(
			'ok'      => ! empty( $notice['ok'] ),
			'message' => (string) $notice['message'],
		);
	}

	/**
	 * Run one action on one quote.
	 *
	 * @param string              $action One of ACTIONS.
	 * @param int                 $id     Quote id.
	 * @param array<string,mixed> $post   The unslashed form.
	 * @return array{ok:bool,message:string}
	 */
	public static function process( string $action, int $id, array $post ): array {
		if ( ! current_user_can( QuotesScreen::CAPABILITY ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Registered by WooCommerce.
			return self::fail( __( 'Sorry, you are not allowed to change quotes.', 'performant-request-a-quote' ) );
		}
		$quote = ( new Repository() )->get( $id );
		if ( null === $quote || ! in_array( $action, self::ACTIONS, true ) ) {
			return self::fail( __( 'Quote not found.', 'performant-request-a-quote' ) );
		}
		$status = (string) $quote['status'];
		if ( 'perfquote_decline' === $action || 'perfquote_close' === $action ) {
			return self::finish( $id, 'perfquote_decline' === $action ? Status::DECLINED : Status::CLOSED );
		}
		if ( ! self::editable( $status ) || ( 'perfquote_save' === $action && Status::NEW !== $status ) ) {
			return self::fail( __( 'This quote can no longer be edited.', 'performant-request-a-quote' ) );
		}
		$send  = 'perfquote_send' === $action;
		$input = QuoteForm::read( $id, $post, $send );
		if ( is_string( $input ) ) {
			return self::fail( $input );
		}
		self::write( $id, $input, $send );
		if ( ! $send ) {
			return self::done( __( 'Quote saved.', 'performant-request-a-quote' ) );
		}
		return self::send( $id, (string) $quote['email'], $input['fields'] );
	}

	/**
	 * Whether the store may still edit a quote in this status (F4: New and Sent only).
	 *
	 * @param string $status Status.
	 */
	public static function editable( string $status ): bool {
		return in_array( $status, array( Status::NEW, Status::SENT ), true );
	}

	/**
	 * Decline or close; the token is kept, so the link says the quote is no longer available (F4).
	 *
	 * @param int    $id Quote id.
	 * @param string $to DECLINED or CLOSED.
	 * @return array{ok:bool,message:string}
	 */
	private static function finish( int $id, string $to ): array {
		$moved = Status::move( $id, $to, Status::STORE );
		if ( is_wp_error( $moved ) ) {
			return self::fail( $moved->get_error_message() );
		}
		return self::done( Status::DECLINED === $to ? __( 'Quote declined.', 'performant-request-a-quote' ) : __( 'Quote closed.', 'performant-request-a-quote' ) );
	}

	/**
	 * Move to Sent with the snapshot, issue a new token (the old link stops working) and tell the email.
	 *
	 * @param int                 $id     Quote id.
	 * @param string              $email  The shopper's address, for the notice.
	 * @param array<string,mixed> $fields The quote's fields already written.
	 * @return array{ok:bool,message:string}
	 */
	private static function send( int $id, string $email, array $fields ): array {
		$moved = Status::move( $id, Status::SENT, Status::STORE, self::sent_fields( $fields ) );
		if ( is_wp_error( $moved ) ) {
			return self::fail( $moved->get_error_message() );
		}
		$repository = new Repository();
		$token      = ( new TokenService( $repository ) )->issue( $id );
		if ( is_wp_error( $token ) ) {
			$error = __( 'The accept link could not be created: send again.', 'performant-request-a-quote' );
			$repository->update( $id, array( 'last_error' => $error ) );
			return self::fail( $error );
		}
		$repository->update( $id, array( 'last_error' => null ) );
		/**
		 * Fires when the store sends a quote; the quote-ready email listens.
		 *
		 * @param int    $id         Quote id.
		 * @param string $accept_url The accept link (its token is stored only as a hash).
		 */
		do_action( 'perfquote_quote_sent', $id, AcceptPage::url( $token ) );
		/* translators: %s: the shopper's email address. */
		return self::done( sprintf( __( 'Quote sent to %s.', 'performant-request-a-quote' ), $email ) );
	}

	/**
	 * The columns written with the move to Sent. The old token hash is cleared in the same write, so the earlier link
	 * stops working even if the new one cannot be stored, and a Send again always changes the row. A re-sent quote may
	 * be reminded once again (F11); an un-migrated table has no reminded column, so it is left out there.
	 *
	 * @param array<string,mixed> $fields Shipping, note, expiry, currency and tax flag.
	 * @return array<string,mixed>
	 */
	private static function sent_fields( array $fields ): array {
		$sent = array(
			'sent_gmt'   => current_time( 'mysql', true ),
			'token_hash' => null,
		);
		if ( Lifecycle::reminders_ready() ) {
			$sent['reminded'] = null;
		}
		return $sent + $fields;
	}

	/**
	 * Store the lines and fields (without changing the status).
	 *
	 * @param int                 $id    Quote id.
	 * @param array<string,mixed> $input From read().
	 * @param bool                $send  Whether the fields go with the status move instead.
	 */
	private static function write( int $id, array $input, bool $send ): void {
		$repository = new Repository();
		$repository->delete_lines( $id, $input['remove'] );
		$repository->update_lines( $id, $input['lines'] );
		if ( ! $send ) {
			$repository->update( $id, $input['fields'] );
		}
	}

	/**
	 * A failure notice.
	 *
	 * @param string $message Text.
	 * @return array{ok:bool,message:string}
	 */
	private static function fail( string $message ): array {
		return array(
			'ok'      => false,
			'message' => $message,
		);
	}

	/**
	 * A success notice.
	 *
	 * @param string $message Text.
	 * @return array{ok:bool,message:string}
	 */
	private static function done( string $message ): array {
		return array(
			'ok'      => true,
			'message' => $message,
		);
	}
}
