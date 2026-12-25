<?php
/**
 * The quote editor's form, read and checked: quantities, prices, shipping, note and Valid until (SPEC F4, §12).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Admin;

use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Settings;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Turns the posted form into columns, or the first problem as a notice naming the field. Writes nothing.
 */
class QuoteForm {

	const NOTE_MAX = 2000;
	const QTY_MAX  = 9999;

	/**
	 * Read and check the form; a string is the first problem, naming the field, and nothing has changed.
	 *
	 * @param int                 $id   Quote id.
	 * @param array<string,mixed> $post The form.
	 * @param bool                $send Whether this is a send (prices, date and page required).
	 * @return array{lines:array<int,array<string,mixed>>,remove:int[],fields:array<string,mixed>}|string
	 */
	public static function read( int $id, array $post, bool $send ) {
		$lines = self::read_lines( $id, is_array( $post['lines'] ?? null ) ? $post['lines'] : array(), $send );
		if ( is_string( $lines ) ) {
			return $lines;
		}
		$fields = self::read_fields( $post, $send );
		if ( is_string( $fields ) ) {
			return $fields;
		}
		if ( $send && ! $lines['lines'] ) {
			return __( 'A quote needs at least one line to be sent.', 'performant-request-a-quote' );
		}
		if ( $send && '' === Settings::quote_page_url() ) {
			return __( 'Choose a quote page on the Settings tab first.', 'performant-request-a-quote' );
		}
		return $lines + array( 'fields' => $fields );
	}

	/**
	 * The lines' quantities and prices, in the order shown, and the lines to remove.
	 *
	 * @param int          $id   Quote id.
	 * @param array<mixed> $rows Line id => quantity, price, remove.
	 * @param bool         $send Whether prices and products are required.
	 * @return array{lines:array<int,array<string,mixed>>,remove:int[]}|string
	 */
	private static function read_lines( int $id, array $rows, bool $send ) {
		$out = array(
			'lines'  => array(),
			'remove' => array(),
		);
		foreach ( ( new Repository() )->lines( $id ) as $index => $line ) {
			$row = is_array( $rows[ $line['id'] ] ?? null ) ? $rows[ $line['id'] ] : array();
			if ( ! empty( $row['remove'] ) ) {
				$out['remove'][] = (int) $line['id'];
				continue;
			}
			$checked = self::read_line( $line, $row, $index + 1, $send );
			if ( is_string( $checked ) ) {
				return $checked;
			}
			$out['lines'][ (int) $line['id'] ] = $checked;
		}
		return $out;
	}

	/**
	 * One line's quantity and price, and on send the stock snapshot (for reference only, not reserved).
	 *
	 * @param array<string,mixed> $line   The stored line.
	 * @param array<string,mixed> $row    Its part of the form.
	 * @param int                 $number Line number shown in notices.
	 * @param bool                $send   Whether this is a send.
	 * @return array<string,mixed>|string
	 */
	private static function read_line( array $line, array $row, int $number, bool $send ) {
		$quantity = isset( $row['quantity'] ) ? (int) $row['quantity'] : (int) $line['quantity'];
		if ( $quantity < 1 || $quantity > self::QTY_MAX ) {
			/* translators: %d: line number. */
			return sprintf( __( 'Line %d: enter a quantity from 1 to 9,999.', 'performant-request-a-quote' ), $number );
		}
		$price = self::money( $row['price'] ?? '' );
		if ( false === $price || ( null === $price && $send ) ) {
			/* translators: %d: line number. */
			return sprintf( null === $price ? __( 'Line %d: enter a quoted price.', 'performant-request-a-quote' ) : __( 'Line %d: enter a price of 0 or more.', 'performant-request-a-quote' ), $number );
		}
		$out = array(
			'quantity'   => $quantity,
			'unit_price' => $price,
		);
		if ( $send ) {
			$product = wc_get_product( (int) ( $line['variation_id'] ? $line['variation_id'] : $line['product_id'] ) );
			if ( ! $product ) {
				/* translators: %s: product name. */
				return sprintf( __( '%s no longer exists: remove the line or close the quote.', 'performant-request-a-quote' ), (string) $line['name'] );
			}
			$out['stock_snapshot'] = $product->managing_stock() ? $product->get_stock_quantity() : null;
		}
		return $out;
	}

	/**
	 * Shipping, note and expiry, and on send the currency and tax-flag snapshot.
	 *
	 * @param array<string,mixed> $post The form.
	 * @param bool                $send Whether this is a send.
	 * @return array<string,mixed>|string
	 */
	private static function read_fields( array $post, bool $send ) {
		$shipping = self::money( $post['shipping'] ?? '' );
		if ( false === $shipping ) {
			return __( 'Fixed shipping must be 0 or more.', 'performant-request-a-quote' );
		}
		$date    = trim( (string) ( $post['valid_until'] ?? '' ) );
		$expires = '' === $date && ! $send ? null : self::expires_gmt( $date );
		if ( false === $expires ) {
			return __( 'Valid until must be today or later.', 'performant-request-a-quote' );
		}
		$fields = array(
			'shipping_amount' => $shipping,
			'store_note'      => mb_substr( sanitize_textarea_field( (string) ( $post['store_note'] ?? '' ) ), 0, self::NOTE_MAX ),
			'expires_gmt'     => $expires,
		);
		if ( $send ) {
			$fields['currency']           = get_woocommerce_currency();
			$fields['prices_include_tax'] = wc_prices_include_tax() ? 1 : 0;
		}
		return $fields;
	}

	/**
	 * 23:59:59 of a Y-m-d date in the store's time zone, as UTC; false for a bad date or one before today.
	 *
	 * @param string $date Y-m-d.
	 * @return string|false
	 */
	public static function expires_gmt( string $date ) {
		$zone = wp_timezone();
		$day  = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $zone );
		if ( ! $day || $day->format( 'Y-m-d' ) !== $date || $date < wp_date( 'Y-m-d' ) ) {
			return false;
		}
		return $day->setTime( 23, 59, 59 )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * A money input: null when blank, false when not a number of 0 or more, else the decimal string.
	 *
	 * @param mixed $raw Input.
	 * @return string|null|false
	 */
	private static function money( $raw ) {
		$raw = trim( is_scalar( $raw ) ? (string) $raw : '' );
		if ( '' === $raw ) {
			return null;
		}
		$value = wc_format_decimal( $raw );
		return is_numeric( $value ) && (float) $value >= 0 ? (string) $value : false;
	}
}
