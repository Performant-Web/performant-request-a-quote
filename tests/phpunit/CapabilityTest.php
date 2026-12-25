<?php
/**
 * Must never 11: no quote data for a user without manage_woocommerce. Later issues add their handlers here.
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Admin\QuotesScreen;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use WPDieException;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.NonceVerification -- Test setup.

/**
 * Covers SPEC §12 CapabilityTest.
 */
class CapabilityTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		( new Repository() )->create(
			array(
				'name'     => 'Secret Shopper',
				'email'    => 'secret@example.com',
				'currency' => 'USD',
			),
			array()
		);
		$_GET = array( 'page' => 'perfquote' );
	}

	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * Roles without the store capability, and a guest.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function users(): array {
		return array(
			'subscriber' => array( 'subscriber' ),
			'customer'   => array( 'customer' ),
			'guest'      => array( '' ),
		);
	}

	/**
	 * The Quotes screen refuses with a 403 before reading a quote.
	 *
	 * @dataProvider users
	 *
	 * @param string $role Role, or '' for a guest.
	 */
	public function test_quotes_screen_refuses_without_manage_woocommerce( string $role ) {
		if ( 'customer' === $role && null === get_role( 'customer' ) ) {
			add_role( 'customer', 'Customer', array( 'read' => true ) );
		}
		wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );

		ob_start();
		$message = '';
		try {
			QuotesScreen::render();
		} catch ( WPDieException $e ) {
			$message = $e->getMessage();
		}
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'Sorry, you are not allowed to manage quotes.', $message );
		$this->assertStringNotContainsString( 'secret@example.com', $output . $message );
		$this->assertStringNotContainsString( 'Secret Shopper', $output . $message );
	}
}
