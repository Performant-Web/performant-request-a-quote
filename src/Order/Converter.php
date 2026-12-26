<?php
/**
 * Quote to order: builds one pending WooCommerce order from a Sent quote (SPEC §9, F5, F8).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Order;

use Performant\RequestAQuote\Catalog\QuoteOnly;
use Performant\RequestAQuote\Quote\Repository;
use Throwable;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Product;
use WP_Error;

/**
 * Turns a Sent quote and the shopper's addresses into one pending order at the quoted prices, or refuses.
 * The status move sent to accepted is the lock: only the request that wins it builds the order.
 */
final class Converter {

	/**
	 * The quote repository.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * The order `build()` has created in the current conversion, so a throw can still delete it.
	 *
	 * @var WC_Order|null
	 */
	private ?WC_Order $building = null;

	/**
	 * Constructor.
	 *
	 * @param Repository $repository The quote repository.
	 */
	public function __construct( Repository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Convert a quote.
	 *
	 * @param int                  $quote_id Quote id.
	 * @param array<string,string> $billing  Billing address (WooCommerce keys, with email and phone).
	 * @param array<string,string> $shipping Shipping address.
	 * @return WC_Order|WP_Error
	 */
	public function convert( int $quote_id, array $billing, array $shipping ) {
		$early = $this->precheck( $quote_id );
		if ( null !== $early ) {
			return $early;
		}
		if ( ! $this->repository->compare_and_set_status( $quote_id, 'sent', 'accepted' ) ) {
			return $this->lost_race( $quote_id );
		}
		$this->building = null;
		QuoteOnly::suspend();
		try {
			$quote = (array) $this->repository->get( $quote_id );
			$lines = $this->repository->lines( $quote_id );
			$error = $this->check_lines( $lines );
			if ( $error ) {
				return $this->roll_back( $quote_id, $error );
			}
			$order = $this->build( $quote, $lines, $billing, $shipping );
			if ( is_wp_error( $order ) ) {
				return $this->roll_back( $quote_id, $order, $this->order_of( $order ) );
			}
			$this->repository->update( $quote_id, array( 'order_id' => $order->get_id() ) );
		} catch ( Throwable $e ) {
			$error = new WP_Error( 'perfquote_failed', $e->getMessage() );
			return $this->roll_back( $quote_id, $error, $this->building, $e->getMessage() );
		} finally {
			QuoteOnly::resume();
		}
		/**
		 * Fires once a quote has become a pending order.
		 *
		 * @param int $order_id The order id.
		 * @param int $quote_id The quote id.
		 */
		do_action( 'perfquote_order_created', $order->get_id(), $quote_id );
		return $order;
	}

	/**
	 * Refusals that need no lock.
	 *
	 * @param int $quote_id Quote id.
	 * @return WP_Error|WC_Order|null
	 */
	private function precheck( int $quote_id ) {
		$quote = $this->repository->get( $quote_id );
		if ( null === $quote ) {
			return new WP_Error( 'perfquote_not_sent', __( 'This quote does not exist.', 'performant-request-a-quote' ) );
		}
		if ( 'accepted' === $quote['status'] ) {
			return $this->lost_race( $quote_id );
		}
		if ( 'sent' !== $quote['status'] ) {
			return new WP_Error( 'perfquote_not_sent', __( 'This quote can\'t be accepted.', 'performant-request-a-quote' ) );
		}
		if ( ! empty( $quote['expires_gmt'] ) && strtotime( $quote['expires_gmt'] . ' UTC' ) <= time() ) {
			return new WP_Error( 'perfquote_expired', __( 'This quote has expired.', 'performant-request-a-quote' ) );
		}
		if ( get_woocommerce_currency() !== $quote['currency'] ) {
			return new WP_Error( 'perfquote_currency', __( 'The store currency changed after this quote was sent.', 'performant-request-a-quote' ) );
		}
		return null;
	}

	/**
	 * What the request that did not win the lock gets.
	 *
	 * @param int $quote_id Quote id.
	 * @return WP_Error|WC_Order
	 */
	private function lost_race( int $quote_id ) {
		$quote = $this->repository->get( $quote_id );
		if ( $quote && 'accepted' === $quote['status'] ) {
			$order = $quote['order_id'] ? wc_get_order( (int) $quote['order_id'] ) : false;
			if ( $order instanceof WC_Order ) {
				return $order;
			}
			return new WP_Error( 'perfquote_in_progress', __( 'This quote is being accepted. Please try again in a moment.', 'performant-request-a-quote' ) );
		}
		return new WP_Error( 'perfquote_not_sent', __( 'This quote can\'t be accepted.', 'performant-request-a-quote' ) );
	}

	/**
	 * Refuse when a product is gone or a line is short, naming the short lines.
	 *
	 * @param array<int,array<string,mixed>> $lines Quote lines.
	 */
	private function check_lines( array $lines ): ?WP_Error {
		$short = array();
		foreach ( $lines as $line ) {
			$product = $this->product( $line );
			if ( ! $product || 'publish' !== $product->get_status() ) {
				return new WP_Error( 'perfquote_unavailable', __( 'A product on this quote is no longer available.', 'performant-request-a-quote' ) );
			}
			if ( ! $product->is_in_stock() || ! $product->has_enough_stock( (int) $line['quantity'] ) ) {
				$short[] = (string) $line['name'];
			}
		}
		return $short ? new WP_Error( 'perfquote_short', __( 'Some products are short of stock.', 'performant-request-a-quote' ), $short ) : null;
	}

	/**
	 * A line's product or variation.
	 *
	 * @param array<string,mixed> $line Quote line.
	 */
	private function product( array $line ): ?WC_Product {
		$product = wc_get_product( (int) ( $line['variation_id'] ? $line['variation_id'] : $line['product_id'] ) );
		return $product instanceof WC_Product ? $product : null;
	}

	/**
	 * Build and save the order.
	 *
	 * @param array<string,mixed>            $quote    The quote.
	 * @param array<int,array<string,mixed>> $lines    Its lines.
	 * @param array<string,string>           $billing  Billing address.
	 * @param array<string,string>           $shipping Shipping address.
	 * @return WC_Order|WP_Error A WP_Error carries the order built so far in its data.
	 */
	private function build( array $quote, array $lines, array $billing, array $shipping ) {
		$order = wc_create_order(
			array(
				'status'      => 'pending',
				'created_via' => 'perfquote',
				'customer_id' => get_current_user_id(),
			)
		);
		if ( $order instanceof WC_Order ) {
			$this->building = $order;
		}
		if ( is_wp_error( $order ) || ! $order->get_id() ) {
			// WooCommerce turns a throw while saving into an error, or into an order that was never stored.
			return new WP_Error( 'perfquote_failed', is_wp_error( $order ) ? $order->get_error_message() : __( 'WooCommerce could not create the order.', 'performant-request-a-quote' ), is_wp_error( $order ) ? null : $order );
		}
		$order->set_currency( (string) $quote['currency'] );
		$order->set_prices_include_tax( false );
		$order->set_address( $billing, 'billing' );
		$order->set_address( $shipping, 'shipping' );
		$needs_shipping = false;
		foreach ( $lines as $line ) {
			$product = $this->product( $line );
			if ( ! $product ) {
				continue;
			}
			$needs_shipping = $needs_shipping || $product->needs_shipping();
			$total          = $this->line_total( $product, $line, ! empty( $quote['prices_include_tax'] ) );
			// Built in memory and saved with the order, not through add_product(), which saves each line twice.
			$item = new WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( (int) $line['quantity'] );
			$item->set_variation( $product->get_parent_id() ? $product->get_variation_attributes() : array() );
			$item->set_subtotal( $total );
			$item->set_total( $total );
			$order->add_item( $item );
		}
		if ( $needs_shipping ) {
			$error = $this->add_shipping( $order, $quote, $shipping );
			if ( $error ) {
				return new WP_Error( $error->get_error_code(), $error->get_error_message(), $order );
			}
		}
		$order->update_meta_data( '_perfquote_quote_id', (int) $quote['id'] );
		$order->update_meta_data( '_perfquote_expires', empty( $quote['expires_gmt'] ) ? 0 : (int) strtotime( $quote['expires_gmt'] . ' UTC' ) );
		$order->calculate_totals( true );
		/* translators: %d: quote id. */
		$order->add_order_note( sprintf( __( 'Created from quote #%d.', 'performant-request-a-quote' ), (int) $quote['id'] ) );
		$saved = wc_get_order( $order->get_id() );
		if ( ! $saved || (int) $saved->get_meta( '_perfquote_quote_id' ) !== (int) $quote['id'] ) {
			return new WP_Error( 'perfquote_failed', __( 'WooCommerce could not save the order.', 'performant-request-a-quote' ), $order );
		}
		return $order;
	}

	/**
	 * A line's total before tax: quantity × the quoted unit price.
	 *
	 * @param WC_Product          $product  The product.
	 * @param array<string,mixed> $line     Quote line.
	 * @param bool                $incl_tax Whether the quoted price includes tax.
	 */
	private function line_total( WC_Product $product, array $line, bool $incl_tax ): float {
		$qty = (int) $line['quantity'];
		if ( $incl_tax ) {
			return (float) wc_get_price_excluding_tax(
				$product,
				array(
					'qty'   => $qty,
					'price' => (float) $line['unit_price'],
				)
			);
		}
		return $qty * (float) $line['unit_price'];
	}

	/**
	 * Add the quote's fixed shipping, or the cheapest rate WooCommerce offers for the address.
	 *
	 * @param WC_Order             $order    The order.
	 * @param array<string,mixed>  $quote    The quote.
	 * @param array<string,string> $shipping Shipping address.
	 */
	private function add_shipping( WC_Order $order, array $quote, array $shipping ): ?WP_Error {
		$item = new WC_Order_Item_Shipping();
		if ( null !== $quote['shipping_amount'] ) {
			$item->set_method_title( __( 'Shipping', 'performant-request-a-quote' ) );
			$item->set_total( (string) $quote['shipping_amount'] );
			$order->add_item( $item );
			return null;
		}
		$rate = $this->cheapest_rate( $order, $shipping );
		if ( ! $rate ) {
			return new WP_Error( 'perfquote_no_shipping', __( 'We can\'t ship to this address.', 'performant-request-a-quote' ) );
		}
		$item->set_shipping_rate( $rate );
		$order->add_item( $item );
		return null;
	}

	/**
	 * The cheapest shipping rate for the order's lines and destination.
	 *
	 * @param WC_Order             $order    The order.
	 * @param array<string,string> $shipping Shipping address.
	 * @return \WC_Shipping_Rate|null
	 */
	private function cheapest_rate( WC_Order $order, array $shipping ) {
		$contents = array();
		$cost     = 0.0;
		foreach ( $order->get_items() as $key => $item ) {
			$product = $item->get_product();
			if ( ! $product || ! $product->needs_shipping() ) {
				continue;
			}
			$cost                  += (float) $item->get_total();
			$contents[ 'q' . $key ] = array(
				'key'               => 'q' . $key,
				'product_id'        => $product->get_parent_id() ? $product->get_parent_id() : $product->get_id(),
				'variation_id'      => $product->get_parent_id() ? $product->get_id() : 0,
				'variation'         => array(),
				'quantity'          => $item->get_quantity(),
				'data'              => $product,
				'line_total'        => (float) $item->get_total(),
				'line_tax'          => 0,
				'line_subtotal'     => (float) $item->get_subtotal(),
				'line_subtotal_tax' => 0,
			);
		}
		$package  = array(
			'contents'        => $contents,
			'contents_cost'   => $cost,
			'applied_coupons' => array(),
			'user'            => array( 'ID' => get_current_user_id() ),
			'destination'     => array(
				'country'   => $shipping['country'] ?? '',
				'state'     => $shipping['state'] ?? '',
				'postcode'  => $shipping['postcode'] ?? '',
				'city'      => $shipping['city'] ?? '',
				'address'   => $shipping['address_1'] ?? '',
				'address_1' => $shipping['address_1'] ?? '',
				'address_2' => $shipping['address_2'] ?? '',
			),
		);
		$rates    = WC()->shipping()->calculate_shipping_for_package( $package )['rates'] ?? array();
		$cheapest = null;
		foreach ( $rates as $rate ) {
			if ( null === $cheapest || (float) $rate->get_cost() < (float) $cheapest->get_cost() ) {
				$cheapest = $rate;
			}
		}
		return $cheapest;
	}

	/**
	 * Put the quote back to Sent and delete a half-built order; return the error.
	 *
	 * @param int           $quote_id Quote id.
	 * @param WP_Error      $error    Why.
	 * @param WC_Order|null $order    The order built so far.
	 * @param string        $reason   Text for last_error, when the failure was a throw.
	 */
	private function roll_back( int $quote_id, WP_Error $error, ?WC_Order $order = null, string $reason = '' ): WP_Error {
		if ( $order && $order->get_id() ) {
			$order->delete( true );
		}
		if ( '' === $reason && 'perfquote_failed' === $error->get_error_code() ) {
			$reason = $error->get_error_message();
		}
		$fields = '' === $reason ? array() : array( 'last_error' => $reason );
		$this->repository->compare_and_set_status( $quote_id, 'accepted', 'sent', $fields );
		return new WP_Error( $error->get_error_code(), $error->get_error_message(), $error->get_error_data() instanceof WC_Order ? null : $error->get_error_data() );
	}

	/**
	 * The order a build error carries, if any.
	 *
	 * @param WP_Error $error The error.
	 */
	private function order_of( WP_Error $error ): ?WC_Order {
		$data = $error->get_error_data();
		return $data instanceof WC_Order ? $data : null;
	}
}
