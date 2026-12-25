<?php
/**
 * Accept\AcceptView: the HTML of a Sent quote on its accept page, and the address form (SPEC §9, F5).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Accept;

use Performant\RequestAQuote\Quote\Repository;

// phpcs:disable WordPress.Security.NonceVerification -- Only re-fills the form after a refused post; AcceptPage checks the nonce.

/**
 * Prints; decides nothing. AcceptPage chooses when to show it.
 */
final class AcceptView {

	/**
	 * Quote number, lines at the quoted prices, shipping, the store's note and the expiry date.
	 *
	 * @param array<string,mixed> $quote A Sent quote.
	 */
	public static function quote( array $quote ): string {
		$money = array( 'currency' => (string) $quote['currency'] );
		$rows  = '';
		$total = 0.0;
		foreach ( ( new Repository() )->lines( (int) $quote['id'] ) as $line ) {
			$sum    = (int) $line['quantity'] * (float) $line['unit_price'];
			$total += $sum;
			$rows  .= sprintf(
				'<tr><td>%s</td><td>%d</td><td>%s</td><td>%s</td></tr>',
				esc_html( (string) $line['name'] ),
				(int) $line['quantity'],
				wp_kses_post( wc_price( (float) $line['unit_price'], $money ) ),
				wp_kses_post( wc_price( $sum, $money ) )
			);
		}
		$head = sprintf(
			'<thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th></tr></thead>',
			esc_html__( 'Product', 'performant-request-a-quote' ),
			esc_html__( 'Quantity', 'performant-request-a-quote' ),
			esc_html__( 'Unit price', 'performant-request-a-quote' ),
			esc_html__( 'Total', 'performant-request-a-quote' )
		);
		$foot = sprintf( '<tfoot><tr><th colspan="3">%s</th><td>%s</td></tr></tfoot>', esc_html__( 'Subtotal', 'performant-request-a-quote' ), wp_kses_post( wc_price( $total, $money ) ) );
		/* translators: %d: quote number. */
		$html = '<h2>' . esc_html( sprintf( __( 'Quote #%d', 'performant-request-a-quote' ), (int) $quote['id'] ) ) . '</h2>'
			. '<table class="perfquote-lines shop_table">' . $head . '<tbody>' . $rows . '</tbody>' . $foot . '</table>';
		if ( null !== $quote['shipping_amount'] ) {
			/* translators: %s: shipping amount. */
			$html .= '<p class="perfquote-shipping-amount">' . sprintf( esc_html__( 'Shipping: %s', 'performant-request-a-quote' ), wp_kses_post( wc_price( (float) $quote['shipping_amount'], $money ) ) ) . '</p>';
		} else {
			$html .= '<p>' . esc_html__( 'Shipping and tax are calculated for your address on the next page.', 'performant-request-a-quote' ) . '</p>';
		}
		if ( '' !== (string) $quote['store_note'] ) {
			$html .= '<div class="perfquote-store-note">' . wpautop( esc_html( (string) $quote['store_note'] ) ) . '</div>';
		}
		if ( ! empty( $quote['expires_gmt'] ) ) {
			$date = wp_date( (string) get_option( 'date_format' ), (int) strtotime( $quote['expires_gmt'] . ' UTC' ) );
			/* translators: %s: date. */
			$html .= '<p class="perfquote-expiry">' . esc_html( sprintf( __( 'Valid until %s', 'performant-request-a-quote' ), (string) $date ) ) . '</p>';
		}
		return $html;
	}

	/**
	 * The billing fields, the shipping fields behind "Ship to a different address?", the nonce and the button.
	 *
	 * @param array<string,mixed> $quote  A Sent quote.
	 * @param string              $token  The link's token.
	 * @param string              $action The nonce action.
	 */
	public static function form( array $quote, string $token, string $action ): string {
		$posted = AcceptPage::is_post() ? wp_unslash( $_POST ) : array();
		$parts  = explode( ' ', (string) $quote['name'], 2 );
		$values = (array) $posted + array(
			'billing_first_name' => $parts[0],
			'billing_last_name'  => $parts[1] ?? '',
			'billing_email'      => (string) $quote['email'],
		);
		$html   = sprintf( '<form class="perfquote-accept-form" method="post" action="%s">', esc_url( AcceptPage::url( $token ) ) )
			. '<input type="hidden" name="action" value="' . esc_attr( AcceptPage::ACTION ) . '" />'
			. '<input type="hidden" name="perfquote" value="' . esc_attr( $token ) . '" />'
			. wp_nonce_field( $action, '_perfquote_nonce', false, false )
			. '<h3>' . esc_html__( 'Billing details', 'performant-request-a-quote' ) . '</h3>'
			. self::fields( 'billing', $values );
		if ( AcceptPage::ships( ( new Repository() )->lines( (int) $quote['id'] ) ) ) {
			$html .= sprintf(
				'<p><label><input type="checkbox" class="perfquote-ship-toggle" name="ship_to_different_address" value="1"%s /> %s</label></p>',
				empty( $values['ship_to_different_address'] ) ? '' : ' checked',
				esc_html__( 'Ship to a different address?', 'performant-request-a-quote' )
			)
				. '<div class="perfquote-shipping">' . self::fields( 'shipping', $values ) . '</div>';
		}
		return $html . '<p><button type="submit" class="button wp-element-button">' . esc_html__( 'Accept and continue', 'performant-request-a-quote' ) . '</button></p></form>';
	}

	/**
	 * WooCommerce's address fields for the chosen country, filled in.
	 *
	 * @param string              $type   'billing' or 'shipping'.
	 * @param array<string,mixed> $values Values by field key.
	 */
	private static function fields( string $type, array $values ): string {
		$country = isset( $values[ $type . '_country' ] ) && is_string( $values[ $type . '_country' ] ) ? $values[ $type . '_country' ] : WC()->countries->get_base_country();
		$html    = '';
		foreach ( WC()->countries->get_address_fields( $country, $type . '_' ) as $key => $field ) {
			$field['return'] = true;
			$value           = isset( $values[ $key ] ) && is_string( $values[ $key ] ) ? $values[ $key ] : ( $type . '_country' === $key ? $country : '' );
			if ( 'shipping' === $type ) {
				// Hidden until the box is ticked; the server checks these only then.
				$field['required'] = false;
			}
			$html .= woocommerce_form_field( $key, $field, $value );
		}
		return $html;
	}

	/**
	 * The text for an error code.
	 *
	 * @param string $code Error code.
	 * @param mixed  $data Short lines' names, for perfquote_short.
	 */
	public static function text( string $code, $data = null ): string {
		if ( 'perfquote_short' === $code && is_array( $data ) && $data ) {
			$lines = array();
			foreach ( $data as $name ) {
				/* translators: %s: product name. */
				$lines[] = sprintf( __( '%s does not have enough stock left; please contact the store to change your quote.', 'performant-request-a-quote' ), (string) $name );
			}
			return implode( "\n", $lines );
		}
		$texts = array(
			'perfquote_no_shipping' => __( 'This store does not ship to that address.', 'performant-request-a-quote' ),
			'perfquote_in_progress' => __( 'Your order is being created. Please reload this page in a moment.', 'performant-request-a-quote' ),
			'perfquote_not_sent'    => __( 'This quote is no longer available.', 'performant-request-a-quote' ),
			'perfquote_expired'     => __( 'This quote is no longer available.', 'performant-request-a-quote' ),
			'perfquote_unavailable' => __( 'This quote is no longer available.', 'performant-request-a-quote' ),
			'perfquote_currency'    => __( 'This quote is no longer available.', 'performant-request-a-quote' ),
		);
		return $texts[ $code ] ?? __( 'We could not create your order, please try again or contact the store', 'performant-request-a-quote' );
	}

	/**
	 * The error above the form: from a post on the page, or the code an admin-post redirect carried.
	 *
	 * @param string $error The error of a post handled on the page, or ''.
	 */
	public static function message( string $error ): string {
		$text = $error;
		if ( '' === $text && isset( $_GET['perfquote_error'] ) ) {
			$code = sanitize_key( wp_unslash( $_GET['perfquote_error'] ) );
			$text = 'invalid' === $code ? __( 'Please check your address.', 'performant-request-a-quote' ) : self::text( $code );
		}
		return '' === $text ? '' : '<div class="perfquote-result" role="alert"><p>' . nl2br( esc_html( $text ) ) . '</p></div>';
	}
}
