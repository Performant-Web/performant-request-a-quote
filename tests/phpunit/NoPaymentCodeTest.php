<?php
/**
 * Must never 2: we run no payment of our own; payment is WooCommerce's order-pay page and the store's gateways (SPEC §7, §12).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Order\Converter;
use Performant\RequestAQuote\Order\ExpiryGuard;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use ReflectionFunction;
use ReflectionMethod;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use WC_Order;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.Security -- Test setup on our own tables and the pay form's globals.

/**
 * Covers the no-payment-code rule: no gateway of ours, no callback of ours on the gateway list, no payment code in src/.
 */
class NoPaymentCodeTest extends WP_UnitTestCase {

	/**
	 * Namespace of our classes.
	 */
	private const NAMESPACE_PREFIX = 'Performant\\RequestAQuote\\';

	/**
	 * Patterns that would mean our code takes or completes a payment.
	 */
	private const FORBIDDEN = array(
		'extends WC_Payment_Gateway' => '/\bextends\s+\\\\?WC_Payment_Gateway\b/',
		'process_payment('           => '/\bprocess_payment\s*\(/',
		'->payment_complete('        => '/->\s*payment_complete\s*\(/',
	);

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		Lifecycle::install();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::lines_table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::quotes_table() );
		StoreFixture::tax( false );
		StoreFixture::seed();
		StoreFixture::reset_stock();
		ExpiryGuard::register();
	}

	/**
	 * The plugin's src directory.
	 */
	private static function src_dir(): string {
		return dirname( __DIR__, 2 ) . '/src';
	}

	/**
	 * A sent quote's order, made by the Converter and payable until its quote expires.
	 */
	private function order(): WC_Order {
		$repo = new Repository();
		$id   = QuoteFixture::create( 1, 'new' );
		foreach ( $repo->lines( $id ) as $line ) {
			$repo->update_lines( $id, array( $line['id'] => array( 'unit_price' => '12.50' ) ) );
		}
		$repo->update(
			$id,
			array(
				'status'      => 'sent',
				'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$address = StoreFixture::address( 'us' );
		$order   = ( new Converter( $repo ) )->convert( $id, $address, $address );
		$this->assertInstanceOf( WC_Order::class, $order, is_wp_error( $order ) ? $order->get_error_message() : '' );
		return $order;
	}

	/**
	 * Register a gateway spy that counts its process_payment() calls, and reload the gateway list.
	 *
	 * @return object The spy; its static $calls counts calls.
	 */
	private function register_spy(): object {
		$spy = new class() extends \WC_Payment_Gateway {
			/**
			 * Calls made.
			 *
			 * @var int
			 */
			public static int $calls = 0;

			public function __construct() {
				$this->id = 'perfquote_spy';
			}

			public function process_payment( $order_id ) {
				++self::$calls;
				return array( 'result' => 'failure' );
			}
		};
		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) use ( $spy ) {
				$gateways[] = $spy;
				return $gateways;
			}
		);
		WC()->payment_gateways()->init();
		return $spy;
	}

	/**
	 * Submit the order-pay form for an order with the given gateway.
	 *
	 * @param WC_Order $order      The order.
	 * @param string   $gateway_id Gateway id to pay with.
	 */
	private function submit_pay_form( WC_Order $order, string $gateway_id ): void {
		global $wp;
		$nonce                             = wp_create_nonce( 'woocommerce-pay' );
		$level                             = ob_get_level();
		$wp->query_vars['order-pay']       = $order->get_id();
		$_GET['key']                       = $order->get_order_key();
		$_POST['woocommerce_pay']          = '1';
		$_POST['payment_method']           = $gateway_id;
		$_REQUEST['woocommerce-pay-nonce'] = $nonce;
		$_POST['woocommerce-pay-nonce']    = $nonce;
		\WC_Form_Handler::pay_action();
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		unset( $_GET['key'], $_POST['woocommerce_pay'], $_POST['payment_method'], $_POST['woocommerce-pay-nonce'], $_REQUEST['woocommerce-pay-nonce'] );
	}

	/**
	 * Reflect a callback from the hook list, whatever its form.
	 *
	 * @param mixed $callback The callback as WordPress stores it.
	 * @return ReflectionFunction|ReflectionMethod
	 */
	private function reflect( $callback ) {
		if ( is_array( $callback ) ) {
			return perfquote_accessible( new ReflectionMethod( $callback[0], $callback[1] ) );
		}
		if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
			return perfquote_accessible( new ReflectionMethod( $callback ) );
		}
		return new ReflectionFunction( $callback );
	}

	public function test_no_gateway_of_ours_is_registered() {
		$gateways = WC()->payment_gateways()->payment_gateways();
		$this->assertNotEmpty( $gateways );
		foreach ( $gateways as $id => $gateway ) {
			$this->assertNotSame( 0, strpos( get_class( $gateway ), self::NAMESPACE_PREFIX ), "Gateway $id is ours" );
		}
	}

	public function test_no_callback_of_ours_is_attached_to_the_gateway_list() {
		global $wp_filter;
		$hook      = $wp_filter['woocommerce_payment_gateways'] ?? null;
		$callbacks = $hook ? $hook->callbacks : array();
		$offenders = array();
		foreach ( $callbacks as $priority => $registered ) {
			foreach ( $registered as $id => $entry ) {
				$file = (string) $this->reflect( $entry['function'] )->getFileName();
				if ( 0 === strpos( $file, self::src_dir() ) ) {
					$offenders[] = "$priority $id $file";
				}
			}
		}
		$this->assertSame( array(), $offenders );
	}

	public function test_src_has_no_payment_code() {
		$offenders = array();
		$files     = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::src_dir() ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads our own source file from disk; no remote request.
			$code = (string) file_get_contents( $file->getPathname() );
			foreach ( self::FORBIDDEN as $label => $pattern ) {
				if ( preg_match( $pattern, $code ) ) {
					$offenders[] = $file->getPathname() . ' contains ' . $label;
				}
			}
		}
		$this->assertSame( array(), $offenders );
	}

	public function test_pay_action_before_expiry_goes_through_the_stores_gateway_once() {
		$order = $this->order();
		$this->assertTrue( $order->needs_payment() );
		$spy = $this->register_spy();

		$this->submit_pay_form( $order, 'perfquote_spy' );

		$this->assertSame( 1, $spy::$calls );
	}
}
