<?php
/**
 * Accept\QuoteDocument: the printable document of one quote, its print rules and the print button
 * (SPEC §9, §10, F10).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Accept;

use Performant\RequestAQuote\Admin\QuotesScreen;
use Performant\RequestAQuote\Frontend\QuotePage;
use Performant\RequestAQuote\Quote\Repository;

/**
 * Prints; decides nothing about who may see it. AcceptPage shows it only for a quote that can still be accepted.
 */
final class QuoteDocument {

	const SCRIPT = 'perfquote-print';

	const ACTION = 'perfquote_print';

	/**
	 * Hook the admin print route. Shop managers reach it only from the quote editor's Print link.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'print_admin' ) );
	}

	/**
	 * The admin-post route: the document as a standalone page, with no admin menu and no theme.
	 */
	public static function print_admin(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- print_page() checks the nonce before it reads anything.
		$id   = isset( $_GET['quote'] ) ? absint( wp_unslash( $_GET['quote'] ) ) : 0;
		$page = self::print_page( $id );
		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		header( 'X-Robots-Tag: noindex' );
		echo $page; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- print_page() escapes every value.
		exit;
	}

	/**
	 * The full page for one quote, after the capability, nonce and quote checks (wp_die() otherwise).
	 *
	 * @param int $id Quote id.
	 */
	public static function print_page( int $id ): string {
		QuotesScreen::check_capability();
		check_admin_referer( self::nonce_action( $id ) );
		$repository = new Repository();
		$quote      = $repository->get( $id );
		if ( null === $quote ) {
			wp_die( esc_html__( 'That quote could not be found.', 'performant-request-a-quote' ), '', array( 'response' => 404 ) );
		}
		if ( ! self::all_priced( $id ) ) {
			wp_die( esc_html__( 'Enter a price for every line before printing.', 'performant-request-a-quote' ), '', array( 'response' => 400 ) );
		}
		/* translators: %d: quote number. */
		$title = sprintf( __( 'Quote #%d', 'performant-request-a-quote' ), $id );
		return '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="' . esc_attr( get_bloginfo( 'charset' ) ) . '" />'
			. '<meta name="robots" content="noindex" /><title>' . esc_html( $title ) . '</title>'
			. '<style>' . self::STYLE . '</style></head><body>'
			. '<p><button type="button" class="button perfquote-print">' . esc_html__( 'Print or save this quote', 'performant-request-a-quote' ) . '</button></p>'
			. self::html( $quote )
			. '<script>' . self::JS . '</script></body></html>';
	}

	/**
	 * Whether the quote has lines and every one has a quoted price: an unpriced document is not a quote (F4).
	 *
	 * @param int $id Quote id.
	 */
	public static function all_priced( int $id ): bool {
		$lines = ( new Repository() )->lines( $id );
		if ( array() === $lines ) {
			return false;
		}
		foreach ( $lines as $line ) {
			if ( null === $line['unit_price'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The nonce action of one quote's print link.
	 *
	 * @param int $id Quote id.
	 */
	public static function nonce_action( int $id ): string {
		return 'perfquote_print_' . $id;
	}

	/**
	 * The admin link to print one quote.
	 *
	 * @param int $id Quote id.
	 */
	public static function print_url( int $id ): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'quote'    => $id,
				'_wpnonce' => wp_create_nonce( self::nonce_action( $id ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Print rules: hide the form, the buttons and the theme's frame; show the print-only parts; keep rows whole.
	 * Logical properties, so a right-to-left page mirrors.
	 */
	const STYLE = '.perfquote-print-only{display:none}'
		. '@media print{'
		. 'header,footer,nav,.site-header,.site-footer,.perfquote-accept-form,.perfquote-print,.perfquote-result{display:none!important}'
		. '.perfquote-document .perfquote-print-only{display:block}'
		. '.perfquote-document tr{break-inside:avoid}'
		. '.perfquote-document th,.perfquote-document td{text-align:start}'
		. '.perfquote-document{margin-inline-start:0;padding-inline-start:0}'
		. '}';

	/**
	 * Shows the button only when JavaScript runs; without it the browser's own Print still works.
	 */
	const JS = 'document.querySelectorAll(".perfquote-print").forEach(function(b){b.hidden=false;b.onclick=function(){window.print()}});';

	/**
	 * The store name, the quote as on the accept page, and the tax note. No token, no link.
	 *
	 * @param array<string,mixed> $quote A quote.
	 */
	public static function html( array $quote ): string {
		$tax = ! empty( $quote['prices_include_tax'] )
			? __( 'Prices include tax.', 'performant-request-a-quote' )
			: __( 'Prices exclude tax; tax is calculated for your address.', 'performant-request-a-quote' );
		return '<div class="perfquote-document">'
			. '<p class="perfquote-store-name perfquote-print-only"><strong>' . esc_html( get_bloginfo( 'name' ) ) . '</strong></p>'
			. AcceptView::quote( $quote )
			. '<p class="perfquote-tax-note perfquote-print-only">' . esc_html( $tax ) . '</p>'
			. '</div>';
	}

	/**
	 * The file a PDF plugin made for the quote being emailed; read by attach().
	 *
	 * @var string
	 */
	private static $file = '';

	/**
	 * What a PDF plugin gets for one quote (F10). Never the token, its hash, the accept link or the order.
	 *
	 * @param array<string,mixed>            $quote A quote.
	 * @param array<int,array<string,mixed>> $lines Its lines, as Repository::lines() returns them.
	 * @return array<string,mixed>
	 */
	public static function data( array $quote, array $lines ): array {
		$items    = array();
		$subtotal = 0.0;
		foreach ( $lines as $line ) {
			$price = null === $line['unit_price'] || '' === $line['unit_price'] ? null : (float) $line['unit_price'];
			$total = null === $price ? null : $price * (int) $line['quantity'];

			$items[] = array(
				'name'         => (string) $line['name'],
				'product_id'   => (int) $line['product_id'],
				'variation_id' => (int) $line['variation_id'],
				'quantity'     => (int) $line['quantity'],
				'unit_price'   => $price,
				'total'        => $total,
			);

			$subtotal += (float) $total;
		}
		$shipping = $quote['shipping_amount'] ?? null;
		return array(
			'id'                 => (int) $quote['id'],
			'number'             => (string) $quote['id'],
			'store_name'         => (string) get_bloginfo( 'name' ),
			'customer_name'      => (string) $quote['name'],
			'customer_email'     => (string) $quote['email'],
			'currency'           => (string) $quote['currency'],
			'prices_include_tax' => ! empty( $quote['prices_include_tax'] ),
			'sent_gmt'           => (string) ( $quote['sent_gmt'] ?? '' ),
			'expires_gmt'        => (string) ( $quote['expires_gmt'] ?? '' ),
			'store_note'         => (string) ( $quote['store_note'] ?? '' ),
			'shipping_amount'    => null === $shipping || '' === $shipping ? null : (float) $shipping,
			'subtotal'           => round( $subtotal, 4 ),
			'lines'              => $items,
		);
	}

	/**
	 * Ask a PDF plugin for the quote's file, only when one is listening. '' when there is no usable file.
	 *
	 * @param int $quote_id Quote id.
	 */
	public static function file_for( int $quote_id ): string {
		self::$file = '';
		if ( ! has_filter( 'perfquote_quote_document_data' ) ) {
			return '';
		}
		$repository = new Repository();
		$quote      = $repository->get( $quote_id );
		if ( null === $quote ) {
			return '';
		}
		/**
		 * Filters a quote's data so a PDF plugin can make a file of it for the "Your quote" email (F10).
		 *
		 * Runs only when that email is sent. Return the path of a readable local file to attach it; return
		 * anything else (the array, null) for no file. The file stays yours: we never delete it.
		 *
		 * @param array    $data {
		 *     The quote. Never holds the token, its hash, the accept link or the order.
		 *
		 *     @type int        $id                 Quote id.
		 *     @type string     $number             Quote number as shown.
		 *     @type string     $store_name         Site name.
		 *     @type string     $customer_name      Shopper's name.
		 *     @type string     $customer_email     Shopper's email.
		 *     @type string     $currency           Currency code.
		 *     @type bool       $prices_include_tax Whether the prices include tax.
		 *     @type string     $sent_gmt           Sent date, GMT (Y-m-d H:i:s), or ''.
		 *     @type string     $expires_gmt        Expiry date, GMT (Y-m-d H:i:s), or ''.
		 *     @type string     $store_note         The store's note.
		 *     @type float|null $shipping_amount    Shipping, or null.
		 *     @type float      $subtotal           Sum of the line totals.
		 *     @type array[]    $lines              In order: name, product_id, variation_id, quantity, unit_price, total.
		 * }
		 * @param int      $quote_id Quote id.
		 */
		self::$file = self::path( apply_filters( 'perfquote_quote_document_data', self::data( $quote, $repository->lines( $quote_id ) ), $quote_id ) );
		return self::$file;
	}

	/**
	 * The filter's return as a file path, or '' when it is not one we can attach.
	 *
	 * @param mixed $result What the filter returned.
	 */
	private static function path( $result ): string {
		return self::usable( $result ) ? $result : '';
	}

	/**
	 * A non-empty local path to a readable file: no URL or stream wrapper, no directory.
	 *
	 * @param mixed $path What the filter returned.
	 * @phpstan-assert-if-true non-empty-string $path
	 */
	private static function usable( $path ): bool {
		return is_string( $path ) && '' !== $path && false === strpos( $path, '://' ) && is_file( $path ) && is_readable( $path );
	}

	/**
	 * The woocommerce_email_attachments callback: add the file to the "Your quote" email only.
	 *
	 * @param mixed  $attachments  Attachments so far.
	 * @param string $email_id     The email's id.
	 * @param mixed  $email_object The email's object.
	 * @param mixed  $email        The email.
	 * @return array<int|string,mixed>
	 */
	public static function attach( $attachments, $email_id, $email_object = null, $email = null ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WooCommerce passes them.
		$attachments = is_array( $attachments ) ? $attachments : array();
		if ( 'perfquote_quote_ready' === $email_id && '' !== self::$file ) {
			$attachments[] = self::$file;
		}
		return $attachments;
	}

	/**
	 * The "Print or save this quote" button, hidden until the script shows it.
	 */
	public static function button(): string {
		return '<p><button type="button" class="button wp-element-button perfquote-print" hidden>' . esc_html__( 'Print or save this quote', 'performant-request-a-quote' ) . '</button></p>';
	}

	/**
	 * The print rules on the quote page's own style and the button's script, inline: no new file.
	 */
	public static function enqueue(): void {
		wp_add_inline_style( QuotePage::HANDLE, self::STYLE );
		wp_register_script( self::SCRIPT, false, array(), PERFQUOTE_VERSION, true );
		wp_add_inline_script( self::SCRIPT, self::JS );
		wp_enqueue_script( self::SCRIPT );
	}
}
