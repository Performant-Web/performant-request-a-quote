<?php
/**
 * The single-quote editor: lines with the shop price for reference, prices, note, expiry, shipping (SPEC F4, §9).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Admin;

use Performant\RequestAQuote\Accept\QuoteDocument;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\Status;
use Performant\RequestAQuote\Settings;

/**
 * Prints the editor for QuotesScreen's `quote` route. Inputs only for New and Sent; the actions are QuoteActions.
 */
class QuoteEditor {

	/**
	 * Hook the editor route and its actions.
	 */
	public static function register(): void {
		add_action( 'perfquote_quote_editor', array( self::class, 'render' ) );
		QuoteActions::register();
	}

	/**
	 * The editor for one quote.
	 *
	 * @param array<string,mixed> $quote The quote.
	 */
	public static function render( array $quote ): void {
		QuotesScreen::check_capability();
		$id       = (int) $quote['id'];
		$editable = QuoteActions::editable( (string) $quote['status'] );
		self::render_notices( $quote );
		self::render_header( $quote );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="perfquote-editor">';
		echo '<input type="hidden" name="quote" value="' . esc_attr( (string) $id ) . '" />';
		wp_nonce_field( QuoteActions::nonce_action( $id ) );
		self::render_lines( $id, $editable );
		self::render_fields( $quote, $editable );
		if ( $editable ) {
			self::render_buttons( (string) $quote['status'] );
		}
		self::render_print_link( $id );
		echo '</form>';
	}

	/**
	 * Print, for any status, once every line has a quoted price; it opens the document in a new tab.
	 *
	 * @param int $id Quote id.
	 */
	private static function render_print_link( int $id ): void {
		if ( ! QuoteDocument::all_priced( $id ) ) {
			return;
		}
		echo '<p><a class="button" target="_blank" rel="noopener" href="' . esc_url( QuoteDocument::print_url( $id ) ) . '">' . esc_html__( 'Print', 'performant-request-a-quote' ) . '</a></p>';
	}

	/**
	 * The last action's notice and the quote's last error.
	 *
	 * @param array<string,mixed> $quote The quote.
	 */
	private static function render_notices( array $quote ): void {
		$notice = QuoteActions::take_notice();
		if ( $notice ) {
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				$notice['ok'] ? 'success' : 'error',
				esc_html( $notice['message'] )
			);
		}
		if ( ! empty( $quote['last_error'] ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( (string) $quote['last_error'] ) . '</p></div>';
		}
	}

	/**
	 * Number, status, date, name, email, the shopper's note and the order.
	 *
	 * @param array<string,mixed> $quote The quote.
	 */
	private static function render_header( array $quote ): void {
		/* translators: %d: quote number. */
		echo '<h2>' . esc_html( sprintf( __( 'Quote #%d', 'performant-request-a-quote' ), (int) $quote['id'] ) ) . '</h2>';
		echo '<p><strong>' . esc_html__( 'Status:', 'performant-request-a-quote' ) . '</strong> <span class="perfquote-status">' . esc_html( Status::label( (string) $quote['status'] ) ) . '</span>';
		echo ' &middot; ' . esc_html( (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $quote['created_gmt'] . ' UTC' ) ) ) . '</p>';
		echo '<p>' . esc_html( (string) $quote['name'] ) . ' &lt;<a href="' . esc_url( 'mailto:' . $quote['email'] ) . '">' . esc_html( (string) $quote['email'] ) . '</a>&gt;</p>';
		if ( '' !== (string) $quote['note'] ) {
			echo '<blockquote class="perfquote-shopper-note">' . nl2br( esc_html( (string) $quote['note'] ) ) . '</blockquote>';
		}
		$order = $quote['order_id'] ? wc_get_order( (int) $quote['order_id'] ) : false;
		if ( $order instanceof \WC_Order ) {
			/* translators: %s: order number. */
			echo '<p><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html( sprintf( __( 'Order #%s', 'performant-request-a-quote' ), $order->get_order_number() ) ) . '</a></p>';
		}
	}

	/**
	 * The lines table.
	 *
	 * @param int  $id       Quote id.
	 * @param bool $editable Whether to print inputs.
	 */
	private static function render_lines( int $id, bool $editable ): void {
		echo '<table class="widefat striped perfquote-lines"><thead><tr>';
		$heads = array( __( 'Product', 'performant-request-a-quote' ), __( 'Quantity', 'performant-request-a-quote' ), __( 'Current shop price', 'performant-request-a-quote' ), __( 'Quoted unit price', 'performant-request-a-quote' ) );
		if ( $editable ) {
			$heads[] = __( 'Remove', 'performant-request-a-quote' );
		}
		foreach ( $heads as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( ( new Repository() )->lines( $id ) as $line ) {
			self::render_line( $line, $editable );
		}
		echo '</tbody></table>';
	}

	/**
	 * One line.
	 *
	 * @param array<string,mixed> $line     The line.
	 * @param bool                $editable Whether to print inputs.
	 */
	private static function render_line( array $line, bool $editable ): void {
		$product = wc_get_product( (int) ( $line['variation_id'] ? $line['variation_id'] : $line['product_id'] ) );
		$name    = esc_html( (string) $line['name'] );
		$key     = 'lines[' . (int) $line['id'] . ']';
		if ( $product ) {
			$name = '<a href="' . esc_url( (string) get_edit_post_link( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ) ) . '">' . $name . '</a>';
			if ( $product->is_type( 'variation' ) ) {
				$name .= '<br /><small>' . esc_html( wc_get_formatted_variation( $product, true ) ) . '</small>';
			}
		} else {
			$name .= ' ' . esc_html__( '(deleted)', 'performant-request-a-quote' );
		}
		$price = null === $line['unit_price'] ? '' : wc_format_localized_decimal( wc_format_decimal( $line['unit_price'], wc_get_price_decimals() ) );
		$label = (string) $line['name'];
		echo '<tr><td>' . wp_kses_post( $name ) . '</td>';
		if ( $editable ) {
			echo '<td><input type="number" name="' . esc_attr( $key . '[quantity]' ) . '" value="' . esc_attr( (string) $line['quantity'] ) . '" min="1" max="9999" step="1" class="small-text" aria-label="' . esc_attr( $label ) . '" /></td>';
		} else {
			echo '<td>' . esc_html( (string) $line['quantity'] ) . '</td>';
		}
		echo '<td>' . ( $product ? self::price( $product->get_price() ) : '&mdash;' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce's price HTML.
		if ( $editable ) {
			echo '<td><input type="number" name="' . esc_attr( $key . '[price]' ) . '" value="' . esc_attr( (string) $price ) . '" min="0" step="any" class="perfquote-price" aria-label="' . esc_attr( $label ) . '" /></td>';
			echo '<td><input type="checkbox" name="' . esc_attr( $key . '[remove]' ) . '" value="1" aria-label="' . esc_attr( $label ) . '" /></td>';
		} else {
			echo '<td>' . ( '' === $price ? '&mdash;' : self::price( $line['unit_price'] ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce's price HTML.
		}
		echo '</tr>';
	}

	/**
	 * Fixed shipping, the note to the customer and Valid until.
	 *
	 * @param array<string,mixed> $quote    The quote.
	 * @param bool                $editable Whether to print inputs.
	 */
	private static function render_fields( array $quote, bool $editable ): void {
		$shipping = null === $quote['shipping_amount'] ? '' : wc_format_decimal( $quote['shipping_amount'], wc_get_price_decimals() );
		$until    = (string) ( $quote['expires_gmt'] ? wp_date( 'Y-m-d', (int) strtotime( $quote['expires_gmt'] . ' UTC' ) ) : wp_date( 'Y-m-d', time() + Settings::expiry_days() * DAY_IN_SECONDS ) );
		if ( ! $editable ) {
			self::render_fields_text( $quote, $shipping );
			return;
		}
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row"><label for="perfquote-shipping">' . esc_html__( 'Fixed shipping (optional)', 'performant-request-a-quote' ) . '</label></th>';
		echo '<td><input type="number" id="perfquote-shipping" name="shipping" min="0" step="any" value="' . esc_attr( (string) $shipping ) . '" /></td></tr>';
		echo '<tr><th scope="row"><label for="perfquote-store-note">' . esc_html__( 'Note to the customer', 'performant-request-a-quote' ) . '</label></th>';
		echo '<td><textarea id="perfquote-store-note" name="store_note" rows="4" cols="60" maxlength="2000">' . esc_textarea( (string) $quote['store_note'] ) . '</textarea></td></tr>';
		echo '<tr><th scope="row"><label for="perfquote-valid-until">' . esc_html__( 'Valid until', 'performant-request-a-quote' ) . '</label></th>';
		echo '<td><input type="date" id="perfquote-valid-until" name="valid_until" min="' . esc_attr( (string) wp_date( 'Y-m-d' ) ) . '" value="' . esc_attr( (string) $until ) . '" /></td></tr>';
		echo '</tbody></table>';
	}

	/**
	 * The same fields as text, for a quote the store can no longer edit.
	 *
	 * @param array<string,mixed> $quote    The quote.
	 * @param string              $shipping Fixed shipping, '' for none.
	 */
	private static function render_fields_text( array $quote, string $shipping ): void {
		$rows = array(
			array( __( 'Fixed shipping', 'performant-request-a-quote' ), '' === $shipping ? '&mdash;' : self::price( $shipping ) ),
			array( __( 'Note to the customer', 'performant-request-a-quote' ), nl2br( esc_html( (string) $quote['store_note'] ) ) ),
			array( __( 'Valid until', 'performant-request-a-quote' ), $quote['expires_gmt'] ? esc_html( (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $quote['expires_gmt'] . ' UTC' ) ) ) : '&mdash;' ),
		);
		echo '<table class="form-table"><tbody>';
		foreach ( $rows as list( $label, $html ) ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each value is escaped above.
		}
		echo '</tbody></table>';
	}

	/**
	 * A price as WooCommerce prints it; its HTML is WooCommerce's own, already escaped.
	 *
	 * @param mixed $amount Amount.
	 */
	private static function price( $amount ): string {
		return wc_price( (float) $amount );
	}

	/**
	 * Save (New only), Send quote or Send again, Decline, Close.
	 *
	 * @param string $status The quote's status.
	 */
	private static function render_buttons( string $status ): void {
		echo '<p class="submit">';
		if ( Status::NEW === $status ) {
			echo '<button type="submit" name="action" value="perfquote_save" class="button">' . esc_html__( 'Save', 'performant-request-a-quote' ) . '</button> ';
		}
		$send = Status::SENT === $status ? __( 'Send again', 'performant-request-a-quote' ) : __( 'Send quote', 'performant-request-a-quote' );
		echo '<button type="submit" name="action" value="perfquote_send" class="button button-primary">' . esc_html( $send ) . '</button> ';
		echo '<button type="submit" name="action" value="perfquote_decline" class="button">' . esc_html__( 'Decline', 'performant-request-a-quote' ) . '</button> ';
		echo '<button type="submit" name="action" value="perfquote_close" class="button">' . esc_html__( 'Close', 'performant-request-a-quote' ) . '</button>';
		echo '</p>';
	}
}
