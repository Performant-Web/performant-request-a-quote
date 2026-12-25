<?php
/**
 * Must never 1: no flow sends an HTTP request off the site (SPEC §7, §12). Later issues add their flows here.
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Request\FormHandler;
use Performant\RequestAQuote\Request\SpamGuard;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WP_UnitTestCase;

/**
 * A pre_http_request recorder sees zero requests in every flow.
 */
class NoOutboundTest extends WP_UnitTestCase {

	/**
	 * URLs requested during the flow.
	 *
	 * @var string[]
	 */
	private $requests = array();

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		Lifecycle::install();
		$this->requests = array();
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) {
				$this->requests[] = $url;
				return new \WP_Error( 'perfquote_test_no_http', 'Blocked in NoOutboundTest.' );
			},
			10,
			3
		);
	}

	private function request( array $fields = array() ): array {
		$ids     = StoreFixture::seed();
		$handler = new FormHandler( new Repository(), new SpamGuard() );
		return $handler->handle(
			$fields + array(
				'name'       => 'Ada Lovelace',
				'email'      => 'outbound@example.com',
				'form_token' => ( new SpamGuard() )->issue_token( time() - 10 ),
				'lines'      => array( array( 'product_id' => $ids['simple'] ) ),
			),
			''
		);
	}

	public function test_a_stored_request_sends_nothing() {
		$this->assertSame( 'sent', $this->request()['status'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_a_refused_request_sends_nothing() {
		$this->assertSame( 'refused', $this->request( array( 'form_token' => 'bad' ) )['status'] );
		$this->assertSame( array(), $this->requests );
	}
}
