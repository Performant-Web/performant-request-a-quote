<?php
/**
 * Accept\QuoteDocument: the printable document of one quote, its print rules and the print button
 * (SPEC §9, §10, F10).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Accept;

use Performant\RequestAQuote\Frontend\QuotePage;

/**
 * Prints; decides nothing about who may see it. AcceptPage shows it only for a quote that can still be accepted.
 */
final class QuoteDocument {

	const SCRIPT = 'perfquote-print';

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
