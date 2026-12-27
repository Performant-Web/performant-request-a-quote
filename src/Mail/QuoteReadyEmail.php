<?php
/**
 * "Your quote", to the shopper (F4).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Mail;

use Performant\RequestAQuote\Accept\QuoteDocument;
use Performant\RequestAQuote\Quote\Repository;

/**
 * Sent on perfquote_quote_sent to the quote's email only, with the quoted lines, the store's note, the
 * expiry date and the accept link. The link comes from the action: only its hash is stored (§9).
 */
class QuoteReadyEmail extends \WC_Email {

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
	 * The accept link.
	 *
	 * @var string
	 */
	private $accept_url = '';

	/**
	 * Set up the email as WooCommerce's own are.
	 */
	public function __construct() {
		$this->id             = 'perfquote_quote_ready';
		$this->customer_email = true;
		$this->title          = __( 'Your quote', 'performant-request-a-quote' );
		$this->description    = __( 'Sent to the shopper when the store sends a quote.', 'performant-request-a-quote' );
		$this->template_html  = 'emails/perfquote-quote-ready.php';
		$this->template_plain = 'emails/plain/perfquote-quote-ready.php';
		$this->template_base  = PERFQUOTE_DIR . '/templates/';
		$this->placeholders   = array( '{quote_number}' => '' );
		parent::__construct();
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject(): string {
		return __( 'Your quote from {site_title}', 'performant-request-a-quote' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading(): string {
		return __( 'Your quote', 'performant-request-a-quote' );
	}

	/**
	 * Send it for one quote.
	 *
	 * @param int    $quote_id   Quote id.
	 * @param string $accept_url The accept link.
	 */
	public function trigger( int $quote_id, string $accept_url ): bool {
		$repository = new Repository();
		$quote      = $repository->get( $quote_id );
		if ( ! $quote || ! $this->is_enabled() || ! is_email( (string) $quote['email'] ) ) {
			return false;
		}
		$this->quote                          = $quote;
		$this->lines                          = $repository->lines( $quote_id );
		$this->accept_url                     = $accept_url;
		$this->recipient                      = (string) $quote['email'];
		$this->placeholders['{quote_number}'] = (string) $quote_id;

		$this->setup_locale();
		// The PDF plugin's file goes on this email only: hooked just for this send (F10).
		$attach = '' !== QuoteDocument::file_for( $quote_id );
		if ( $attach ) {
			add_filter( 'woocommerce_email_attachments', array( QuoteDocument::class, 'attach' ), 10, 4 );
		}
		try {
			$sent = QuoteEmails::record(
				$quote_id,
				(string) $quote['last_error'],
				function () {
					return $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
				}
			);
		} finally {
			if ( $attach ) {
				remove_filter( 'woocommerce_email_attachments', array( QuoteDocument::class, 'attach' ), 10 );
			}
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
	 * What the templates get: amounts already formatted in the quote's currency, the expiry in the store's
	 * time zone.
	 *
	 * @param bool $plain_text Plain or HTML.
	 * @return array<string,mixed>
	 */
	private function template_args( bool $plain_text ): array {
		$currency = (string) ( $this->quote['currency'] ?? '' );
		$lines    = array();
		foreach ( $this->lines as $line ) {
			$has_price = null !== $line['unit_price'] && '' !== $line['unit_price'];
			$lines[]   = array(
				'name'       => (string) $line['name'],
				'quantity'   => (int) $line['quantity'],
				'unit_price' => $has_price ? $this->money( (float) $line['unit_price'], $currency, $plain_text ) : '',
				'total'      => $has_price ? $this->money( (float) $line['unit_price'] * (int) $line['quantity'], $currency, $plain_text ) : '',
			);
		}
		$shipping = (string) ( $this->quote['shipping_amount'] ?? '' );
		$expires  = (string) ( $this->quote['expires_gmt'] ?? '' );
		return array(
			'quote'              => $this->quote,
			'lines'              => $lines,
			'shipping'           => '' !== $shipping && (float) $shipping > 0 ? $this->money( (float) $shipping, $currency, $plain_text ) : '',
			'store_note'         => (string) ( $this->quote['store_note'] ?? '' ),
			'expires'            => '' !== $expires ? (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $expires . ' UTC' ) ) : '',
			'accept_url'         => $this->accept_url,
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => false,
			'plain_text'         => $plain_text,
			'email'              => $this,
		);
	}

	/**
	 * An amount through wc_price(), as text for the plain email.
	 *
	 * @param float  $amount     Amount.
	 * @param string $currency   Currency code.
	 * @param bool   $plain_text Plain or HTML.
	 */
	private function money( float $amount, string $currency, bool $plain_text ): string {
		$html = wc_price( $amount, array( 'currency' => $currency ) );
		return $plain_text ? html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) : $html;
	}
}
