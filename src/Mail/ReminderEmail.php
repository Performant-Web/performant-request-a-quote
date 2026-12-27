<?php
/**
 * "Quote expiry reminder", to the shopper (F11).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Mail;

use Performant\RequestAQuote\Quote\Repository;

/**
 * Sent once to the quote's email only, before a Sent quote or its unpaid order expires. It never carries the
 * accept link or token (the shopper uses the earlier quote email); for an accepted quote it links to
 * WooCommerce's own pay page for the order. What triggers it is Mail\ExpiryReminders.
 */
class ReminderEmail extends \WC_Email {

	/** The prefix the Quotes screen shows as "Reminder not sent". */
	const REMINDER_ERROR_PREFIX = QuoteEmails::REMINDER_ERROR_PREFIX;

	/**
	 * The quote being reminded.
	 *
	 * @var array<string,mixed>
	 */
	private $quote = array();

	/**
	 * The order's pay link, or '' for a quote not yet accepted.
	 *
	 * @var string
	 */
	private $pay_url = '';

	/**
	 * Set up the email as WooCommerce's own are.
	 */
	public function __construct() {
		$this->id             = 'perfquote_reminder';
		$this->customer_email = true;
		$this->title          = __( 'Quote expiry reminder', 'performant-request-a-quote' );
		$this->description    = __( 'Sent to the shopper once before a quote, or its unpaid order, expires.', 'performant-request-a-quote' );
		$this->template_html  = 'emails/perfquote-reminder.php';
		$this->template_plain = 'emails/plain/perfquote-reminder.php';
		$this->template_base  = PERFQUOTE_DIR . '/templates/';
		$this->placeholders   = array(
			'{quote_number}' => '',
			'{expiry_date}'  => '',
		);
		parent::__construct();
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject(): string {
		return __( 'Your quote #{quote_number} expires on {expiry_date}', 'performant-request-a-quote' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading(): string {
		return __( 'Your quote expires soon', 'performant-request-a-quote' );
	}

	/**
	 * Send it for one quote. Does not set the quote's reminded time: the caller does, on true.
	 *
	 * @param int    $quote_id Quote id.
	 * @param string $pay_url  The order's pay link for an accepted quote, else ''. Never an accept link.
	 */
	public function trigger( int $quote_id, string $pay_url = '' ): bool {
		$quote = ( new Repository() )->get( $quote_id );
		if ( ! $quote || ! $this->is_enabled() || ! is_email( (string) $quote['email'] ) ) {
			return false;
		}
		$this->quote                          = $quote;
		$this->pay_url                        = $pay_url;
		$this->recipient                      = (string) $quote['email'];
		$this->placeholders['{quote_number}'] = (string) $quote_id;
		$this->placeholders['{expiry_date}']  = $this->expiry_date();

		$this->setup_locale();
		try {
			$sent = QuoteEmails::record(
				$quote_id,
				(string) $quote['last_error'],
				function () {
					return $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
				},
				self::REMINDER_ERROR_PREFIX
			);
		} finally {
			$this->restore_locale();
		}
		return $sent;
	}

	/**
	 * HTML body.
	 */
	public function get_content_html(): string {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), '', $this->template_base );
	}

	/**
	 * Plain body.
	 */
	public function get_content_plain(): string {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), '', $this->template_base );
	}

	/**
	 * What the templates get.
	 *
	 * @param bool $plain_text Plain or HTML.
	 * @return array<string,mixed>
	 */
	private function template_args( bool $plain_text ): array {
		return array(
			'quote_number'       => (string) ( $this->quote['id'] ?? '' ),
			'expires'            => $this->expiry_date(),
			'pay_url'            => $this->pay_url,
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => false,
			'plain_text'         => $plain_text,
			'email'              => $this,
		);
	}

	/**
	 * The expiry in the site's date format and time zone, or ''.
	 */
	private function expiry_date(): string {
		$expires = (string) ( $this->quote['expires_gmt'] ?? '' );
		return '' !== $expires ? (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $expires . ' UTC' ) ) : '';
	}
}
