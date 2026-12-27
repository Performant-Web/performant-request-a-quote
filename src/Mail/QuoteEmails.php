<?php
/**
 * The quote emails, registered with WooCommerce (SPEC §9 Mail\QuoteEmails).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Mail;

use Performant\RequestAQuote\Quote\Repository;
use WP_Error;

/**
 * Adds "New quote request", "Your quote" and "Quote expiry reminder" to WooCommerce → Settings → Emails, sends
 * the first two on our actions, and records a failed send on the quote (F2, F11). Nothing is printed to the page.
 */
class QuoteEmails {

	/** The prefix the Quotes screen shows as "Email not sent". */
	const ERROR_PREFIX = 'Email not sent:';

	/** The prefix the Quotes screen shows as "Reminder not sent". Here, not only on ReminderEmail, so the list reads it without loading WC_Email. */
	const REMINDER_ERROR_PREFIX = 'Reminder not sent:';

	/**
	 * Hook the email classes and the two actions.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_email_classes', array( self::class, 'add_classes' ) );
		add_action( 'perfquote_request_created', array( self::class, 'on_request_created' ), 10, 1 );
		add_action( 'perfquote_quote_sent', array( self::class, 'on_quote_sent' ), 10, 2 );
	}

	/**
	 * Our email objects, built once per request.
	 *
	 * @var array<string,\WC_Email>
	 */
	private static $instances = array();

	/**
	 * Our classes next to WooCommerce's, where emails are listed or edited (WooCommerce's settings screen and
	 * the REST API). Not on a front-end page or any other admin screen: WooCommerce builds its mailer there too,
	 * and each email reads its settings option, which would break the +0 queries budget (SPEC §10). A send builds
	 * the email it needs.
	 *
	 * @param mixed $classes Email classes by key.
	 * @return array<string,mixed>
	 */
	public static function add_classes( $classes ): array {
		$classes = is_array( $classes ) ? $classes : array();
		if ( ! self::listed_here() ) {
			return $classes;
		}
		$classes['perfquote_new_request'] = self::instance( 'perfquote_new_request' );
		$classes['perfquote_quote_ready'] = self::instance( 'perfquote_quote_ready' );
		$classes['perfquote_reminder']    = self::instance( 'perfquote_reminder' );
		return $classes;
	}

	/**
	 * Send "New quote request" to the store.
	 *
	 * @param int $quote_id Quote id.
	 */
	public static function on_request_created( $quote_id ): void {
		$email = self::email( 'perfquote_new_request' );
		if ( $email instanceof NewRequestEmail ) {
			$email->trigger( (int) $quote_id );
		}
	}

	/**
	 * Send "Your quote" to the shopper.
	 *
	 * @param int    $quote_id   Quote id.
	 * @param string $accept_url The accept link; only its hash is stored, so it is passed here (§9).
	 */
	public static function on_quote_sent( $quote_id, $accept_url = '' ): void {
		$email = self::email( 'perfquote_quote_ready' );
		if ( $email instanceof QuoteReadyEmail ) {
			$email->trigger( (int) $quote_id, (string) $accept_url );
		}
	}

	/**
	 * Run one send, and set or clear the quote's error from its result: "Email not sent" by default, or the
	 * reminder's own prefix, so a working reminder never clears a failed quote email (F11).
	 * The quote itself is never deleted or moved.
	 *
	 * @param int      $quote_id   Quote id.
	 * @param string   $last_error The quote's last_error before the send, as already read.
	 * @param callable $send       Returns whether wp_mail accepted the message.
	 * @param string   $prefix     What the stored error starts with.
	 */
	public static function record( int $quote_id, string $last_error, callable $send, string $prefix = self::ERROR_PREFIX ): bool {
		$error    = null;
		$listener = static function ( $wp_error ) use ( &$error ) {
			$error = $wp_error instanceof WP_Error ? $wp_error->get_error_message() : '';
		};
		add_action( 'wp_mail_failed', $listener );
		$sent = (bool) $send();
		remove_action( 'wp_mail_failed', $listener );

		$repository = new Repository();
		if ( ! $sent || null !== $error ) {
			$message = (string) $error;
			if ( '' === $message ) {
				$message = __( 'The mail function returned false.', 'performant-request-a-quote' );
			}
			$repository->update( $quote_id, array( 'last_error' => $prefix . ' ' . $message ) );
			return false;
		}
		if ( 0 === strpos( $last_error, $prefix ) ) {
			$repository->update( $quote_id, array( 'last_error' => null ) );
		}
		return true;
	}

	/**
	 * One of our email objects, with WooCommerce's mailer loaded (its header, footer and styles).
	 *
	 * @param string $key Email key.
	 * @return \WC_Email|null
	 */
	private static function email( string $key ) {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		WC()->mailer(); // Loads WC_Email.
		return self::instance( $key );
	}

	/**
	 * The one object of an email for this request.
	 *
	 * @param string $key Email key.
	 */
	private static function instance( string $key ): \WC_Email {
		if ( ! isset( self::$instances[ $key ] ) ) {
			switch ( $key ) {
				case 'perfquote_new_request':
					self::$instances[ $key ] = new NewRequestEmail();
					break;
				case 'perfquote_reminder':
					self::$instances[ $key ] = new ReminderEmail();
					break;
				default:
					self::$instances[ $key ] = new QuoteReadyEmail();
			}
		}
		return self::$instances[ $key ];
	}

	/**
	 * Whether this request may list or edit emails: WooCommerce's settings screen (where the Emails tab lists and
	 * saves them) or REST. Not WP-CLI: it renders front-end pages too (wp profile).
	 */
	private static function listed_here(): bool {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which screen this is.
		return ( is_admin() && 'wc-settings' === $page ) || wp_is_serving_rest_request();
	}
}
