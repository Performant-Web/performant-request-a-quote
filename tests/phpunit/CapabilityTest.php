<?php
/**
 * Must never 11: no quote data for a user without manage_woocommerce. Later issues add their handlers here.
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Accept\QuoteDocument;
use Performant\RequestAQuote\Admin\QuoteActions;
use Performant\RequestAQuote\Admin\QuotesScreen;
use Performant\RequestAQuote\Admin\SettingsTab;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Settings;
use WPDieException;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.NonceVerification -- Test setup.

/**
 * Covers SPEC §12 CapabilityTest.
 */
class CapabilityTest extends WP_UnitTestCase {

	/**
	 * The quote made in set_up().
	 *
	 * @var int
	 */
	private $quote_id;

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		$this->quote_id = (int) ( new Repository() )->create(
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
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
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

	/**
	 * The editor's four actions.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function actions(): array {
		return array_combine( QuoteActions::ACTIONS, array_map( static fn( $a ) => array( $a ), QuoteActions::ACTIONS ) );
	}

	/**
	 * Post an editor action through its admin-post handler; returns whether it stopped with wp_die().
	 *
	 * @param string $action The action.
	 * @param string $nonce  The nonce sent.
	 */
	private function post_action( string $action, string $nonce ): bool {
		$_POST    = array(
			'action'      => $action,
			'quote'       => (string) $this->quote_id,
			'_wpnonce'    => $nonce,
			'store_note'  => 'Changed',
			'valid_until' => wp_date( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ),
		);
		$_REQUEST = $_POST;
		try {
			QuoteActions::handle();
		} catch ( WPDieException $e ) {
			return true;
		}
		return false;
	}

	/**
	 * A subscriber posting any editor action, even with a valid nonce, changes nothing.
	 *
	 * @dataProvider actions
	 *
	 * @param string $action The action.
	 */
	public function test_editor_actions_refuse_a_subscriber( string $action ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$before = ( new Repository() )->get( $this->quote_id );

		$this->assertTrue( $this->post_action( $action, wp_create_nonce( QuoteActions::nonce_action( $this->quote_id ) ) ) );
		$this->assertSame( $before, ( new Repository() )->get( $this->quote_id ) );
		$this->assertSame( 'Sorry, you are not allowed to change quotes.', QuoteActions::process( $action, $this->quote_id, array() )['message'] );
	}

	/**
	 * A shop manager without a valid nonce changes nothing.
	 *
	 * @dataProvider actions
	 *
	 * @param string $action The action.
	 */
	public function test_editor_actions_refuse_a_bad_nonce( string $action ) {
		$user = new \WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$user->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user->ID );
		$before = ( new Repository() )->get( $this->quote_id );

		$this->assertTrue( $this->post_action( $action, 'not-a-nonce' ) );
		$this->assertSame( $before, ( new Repository() )->get( $this->quote_id ) );
	}

	/**
	 * Post the Settings tab through its admin-post handler; returns whether it stopped with wp_die().
	 *
	 * @param string $nonce The nonce sent.
	 */
	private function post_settings( string $nonce ): bool {
		$_POST    = array(
			'action'           => SettingsTab::ACTION,
			'_wpnonce'         => $nonce,
			'button'           => 'all',
			'quote_page'       => '0',
			'expiry_days'      => '30',
			'retention_months' => '6',
			'shop_email'       => 'attacker@example.com',
			'keep_data'        => '1',
			'create_page'      => '1',
		);
		$_REQUEST = $_POST;
		try {
			SettingsTab::handle();
		} catch ( WPDieException $e ) {
			return true;
		}
		return false;
	}

	/**
	 * A subscriber saving the Settings tab, even with a valid nonce, changes nothing.
	 */
	public function test_settings_save_refuses_a_subscriber() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$before = get_option( Settings::KEY );
		$pages  = wp_count_posts( 'page' );

		$this->assertTrue( $this->post_settings( wp_create_nonce( SettingsTab::ACTION ) ) );
		$this->assertSame( $before, get_option( Settings::KEY ) );
		$this->assertEquals( $pages, wp_count_posts( 'page' ) );
		$this->assertFalse( SettingsTab::process( array( 'expiry_days' => '30' ) )['ok'] );
		$this->assertSame( $before, get_option( Settings::KEY ) );
	}

	/**
	 * A shop manager without a valid nonce changes nothing.
	 */
	public function test_settings_save_refuses_a_bad_nonce() {
		$user = new \WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$user->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user->ID );
		$before = get_option( Settings::KEY );

		$this->assertTrue( $this->post_settings( 'not-a-nonce' ) );
		$this->assertSame( $before, get_option( Settings::KEY ) );
	}

	/**
	 * Printing a quote is for manage_woocommerce only: a subscriber, a customer and a guest, each with a valid
	 * nonce, get the capability error and no quote data (SPEC §6.11).
	 */
	public function test_print_refuses_a_subscriber_a_customer_and_a_guest() {
		$_GET     = array(
			'action' => 'perfquote_print',
			'quote'  => (string) $this->quote_id,
		);
		$_REQUEST = $_GET + array( '_wpnonce' => wp_create_nonce( 'perfquote_print_' . $this->quote_id ) );
		$people   = array(
			self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			self::factory()->user->create( array( 'role' => 'customer' ) ),
			0,
		);
		foreach ( $people as $person ) {
			wp_set_current_user( $person );
			try {
				QuoteDocument::print_page( $this->quote_id );
				$this->fail( 'A user without manage_woocommerce printed a quote.' );
			} catch ( WPDieException $e ) {
				$this->assertStringContainsString( 'not allowed to manage quotes', $e->getMessage() );
				$this->assertStringNotContainsString( 'Secret Shopper', $e->getMessage() );
			}
		}
	}
}
