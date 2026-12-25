<?php
/**
 * Request\FormHandler REST routes: token and request (SPEC §9 Hooks and REST, F2).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Request\FormHandler;
use Performant\RequestAQuote\Request\SpamGuard;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test setup on our own tables.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own REST globals and hook.

/**
 * The two public routes, through rest_do_request().
 */
class RestRequestTest extends WP_UnitTestCase {

	/**
	 * Store fixture ids.
	 *
	 * @var array<string,mixed>
	 */
	private $ids;

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		global $wpdb, $wp_rest_server;
		Lifecycle::install();
		$wpdb->query( 'DELETE FROM ' . Lifecycle::lines_table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::quotes_table() );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%perfquote\\_rl\\_%'" );
		wp_cache_flush();
		$this->ids      = StoreFixture::seed();
		$wp_rest_server = null;
		$this->serve();
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Start a fresh server whose routes use the given repository (the plugin's own handler is dropped).
	 *
	 * @param Repository|null $repository Where quotes go.
	 */
	private function serve( ?Repository $repository = null ): void {
		global $wp_rest_server, $wp_filter;
		unset( $wp_filter['rest_api_init'] );
		$handler = new FormHandler( $repository ? $repository : new Repository(), new SpamGuard() );
		add_action( 'rest_api_init', array( $handler, 'register_routes' ) );
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	private function post( array $fields = array() ) {
		$request = new WP_REST_Request( 'POST', '/performant-quote/v1/request' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				$fields + array(
					'name'       => 'Ada',
					'email'      => 'ada@example.com',
					'note'       => '',
					'form_token' => ( new SpamGuard() )->issue_token( time() - 10 ),
					'lines'      => array(
						array(
							'product_id' => $this->ids['simple'],
							'quantity'   => 2,
						),
						array(
							'product_id'   => $this->ids['variable'],
							'variation_id' => $this->ids['variations']['S'],
							'quantity'     => 1,
						),
						array(
							'product_id'   => $this->ids['variable'],
							'variation_id' => $this->ids['variations']['M'],
							'quantity'     => 3,
						),
					),
				)
			)
		);
		return rest_do_request( $request );
	}

	private function quote_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::quotes_table() );
	}

	public function test_token_route_is_public_cacheless_and_stores_nothing() {
		global $wpdb;
		$options = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" );
		$request = new WP_REST_Request( 'GET', '/performant-quote/v1/token' );
		// The headers are added by rest_post_dispatch, which rest_do_request() skips (serve_request() runs it).
		$response = apply_filters( 'rest_post_dispatch', rest_do_request( $request ), rest_get_server(), $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( ( new SpamGuard() )->honeypot_name(), $data['honeypot'] );
		$this->assertSame( 'no-store, private', $response->get_headers()['Cache-Control'] );
		$this->assertArrayNotHasKey( 'Set-Cookie', $response->get_headers() );
		$this->assertSame( '', ( new SpamGuard() )->check( array( 'form_token' => $data['token'] ), 'a@example.com', '', time() + 3 ) );
		$this->assertSame( $options, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ) );
		$this->assertSame( 0, $this->quote_count() );
	}

	public function test_valid_post_stores_one_quote_and_returns_no_id() {
		$response = $this->post();
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertStringContainsString( 'Request sent', $data['message'] );
		$this->assertSame( array( 'message', 'dropped' ), array_keys( $data ) );
		$this->assertSame( 1, $this->quote_count() );
		$this->assertArrayNotHasKey( 'Set-Cookie', $response->get_headers() );
	}

	public function test_refusals_map_to_codes() {
		$empty = $this->post( array( 'lines' => array() ) );
		$this->assertSame( 400, $empty->get_status() );
		$this->assertSame( 'perfquote_empty', $empty->as_error()->get_error_code() );

		$bad = $this->post( array( 'email' => 'nope' ) );
		$this->assertSame( 'perfquote_invalid', $bad->as_error()->get_error_code() );
		$this->assertSame( 'email', $bad->as_error()->get_error_data()['field'] );

		$guard = new SpamGuard();
		$trap  = $this->post( array( $guard->honeypot_name() => 'x' ) );
		$this->assertSame( 400, $trap->get_status() );
		$this->assertSame( 'perfquote_not_sent', $trap->as_error()->get_error_code() );
		$this->assertSame( 0, $this->quote_count() );
	}

	public function test_schema_failures_are_wordpresss_own() {
		$line = array(
			'product_id' => $this->ids['simple'],
			'quantity'   => 0,
		);
		$this->assertSame( 'rest_invalid_param', $this->post( array( 'lines' => array( $line ) ) )->as_error()->get_error_code() );

		$many = array_fill( 0, 101, array_merge( $line, array( 'quantity' => 1 ) ) );
		$this->assertSame( 'rest_invalid_param', $this->post( array( 'lines' => $many ) )->as_error()->get_error_code() );

		$request = new WP_REST_Request( 'POST', '/performant-quote/v1/request' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'name'  => 'A',
					'email' => 'a@example.com',
					'lines' => array(),
				)
			)
		);
		$this->assertSame( 'rest_missing_callback_param', rest_do_request( $request )->as_error()->get_error_code() );
		$this->assertSame( 0, $this->quote_count() );
	}

	public function test_full_returns_503() {
		$capped = new Repository( 5 );
		$quote  = array(
			'name'     => 'X',
			'currency' => 'USD',
		);
		for ( $i = 0; $i < 5; $i++ ) {
			$capped->create( $quote + array( 'email' => "x$i@example.com" ), array() );
		}
		$this->serve( $capped );
		$response = $this->post();
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'perfquote_full', $response->as_error()->get_error_code() );
	}
}
