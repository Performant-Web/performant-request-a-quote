<?php
/**
 * "New quote request", to the store (F2).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Mail;

use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Settings;

/**
 * Sent on perfquote_request_created to the shop email, reply-to the shopper. Never carries a token or an
 * accept link (Must never 10): the store opens the quote in the admin.
 */
class NewRequestEmail extends \WC_Email {

	/**
	 * The quote being sent.
	 *
	 * @var array<string,mixed>
	 */
	private $quote = array();

	/**
	 * Its lines.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $lines = array();

	/**
	 * Set up the email as WooCommerce's own are.
	 */
	public function __construct() {
		$this->id             = 'perfquote_new_request';
		$this->title          = __( 'New quote request', 'performant-request-a-quote' );
		$this->description    = __( 'Sent to the store when a shopper asks for a quote.', 'performant-request-a-quote' );
		$this->template_html  = 'emails/perfquote-new-request.php';
		$this->template_plain = 'emails/plain/perfquote-new-request.php';
		$this->template_base  = PERFQUOTE_DIR . '/templates/';
		$this->placeholders   = array( '{quote_number}' => '' );
		parent::__construct();
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject(): string {
		return __( '[{site_title}]: New quote request #{quote_number}', 'performant-request-a-quote' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading(): string {
		return __( 'New quote request', 'performant-request-a-quote' );
	}

	/**
	 * Send it for one quote.
	 *
	 * @param int $quote_id Quote id.
	 */
	public function trigger( int $quote_id ): bool {
		$repository = new Repository();
		$quote      = $repository->get( $quote_id );
		if ( ! $quote || ! $this->is_enabled() ) {
			return false;
		}
		$this->quote                          = $quote;
		$this->lines                          = $repository->lines( $quote_id );
		$this->recipient                      = Settings::shop_email();
		$this->placeholders['{quote_number}'] = (string) $quote_id;

		$this->setup_locale();
		$sent = QuoteEmails::record(
			$quote_id,
			(string) $quote['last_error'],
			function () {
				return $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			}
		);
		$this->restore_locale();
		return $sent;
	}

	/**
	 * WooCommerce's headers, with the shopper as the reply-to.
	 */
	public function get_headers(): string {
		$headers = parent::get_headers();
		$email   = sanitize_email( (string) ( $this->quote['email'] ?? '' ) );
		if ( '' !== $email && is_email( $email ) ) {
			$name     = trim( preg_replace( '/[\r\n"<>]+/', ' ', (string) ( $this->quote['name'] ?? '' ) ) ?? '' );
			$headers .= 'Reply-to: ' . ( '' !== $name ? $name . ' <' . $email . '>' : $email ) . "\r\n";
		}
		return $headers;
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
			'quote'              => $this->quote,
			'lines'              => $this->lines,
			'admin_url'          => admin_url( 'admin.php?page=perfquote&quote=' . (int) ( $this->quote['id'] ?? 0 ) ),
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => true,
			'plain_text'         => $plain_text,
			'email'              => $this,
		);
	}
}
