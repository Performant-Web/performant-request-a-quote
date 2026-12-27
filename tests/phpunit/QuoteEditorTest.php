<?php
/**
 * Admin\QuoteEditor and Admin\QuoteActions: prices, note, expiry, shipping; save, send, send again, decline, close (F4).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Admin\QuoteActions;
use Performant\RequestAQuote\Admin\QuoteEditor;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\TokenService;
use Performant\RequestAQuote\Settings;
use Performant\RequestAQuote\Tests\Fixtures\SchemaFixture;
use WC_Product_Simple;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test setup.

/**
 * Covers SPEC F4 and §9 Admin\QuotesScreen (editor).
 */
class QuoteEditorTest extends WP_UnitTestCase {

	/**
	 * Where quotes are stored.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Accept links seen by perfquote_quote_sent.
	 *
	 * @var string[]
	 */
	private $sent = array();

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		$this->repository = new Repository();
		$user             = new \WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$user->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user->ID );
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		Settings::save( array( 'quote_page' => $page ) );
		Settings::flush();
		$this->sent = array();
		add_action(
			'perfquote_quote_sent',
			function ( $id, $url ) {
				$this->sent[] = $url;
			},
			10,
			2
		);
	}

	public function tear_down() {
		Settings::save( array( 'quote_page' => 0 ) );
		Settings::flush();
		update_option( 'timezone_string', '' );
		parent::tear_down();
	}

	private function product( string $price, ?int $stock = null ): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( 'Widget ' . $price );
		$product->set_regular_price( $price );
		if ( null !== $stock ) {
			$product->set_manage_stock( true );
			$product->set_stock_quantity( $stock );
		}
		$product->save();
		return $product;
	}

	/**
	 * A New quote with two lines.
	 *
	 * @return array{0:int,1:int[]}
	 */
	private function quote(): array {
		$a  = $this->product( '12.50', 7 );
		$b  = $this->product( '3.00' );
		$id = $this->repository->create(
			array(
				'name'     => 'Nora',
				'email'    => 'nora@example.com',
				'currency' => 'EUR',
			),
			array(
				array(
					'product_id' => $a->get_id(),
					'quantity'   => 2,
					'name'       => $a->get_name(),
				),
				array(
					'product_id' => $b->get_id(),
					'quantity'   => 1,
					'name'       => $b->get_name(),
				),
			)
		);
		return array( $id, array_column( $this->repository->lines( $id ), 'id' ) );
	}

	private function form( array $line_ids, array $prices, string $date ): array {
		$lines = array();
		foreach ( $line_ids as $i => $line_id ) {
			$lines[ $line_id ] = array(
				'quantity' => '2',
				'price'    => $prices[ $i ],
			);
		}
		return array(
			'lines'       => $lines,
			'shipping'    => '',
			'store_note'  => 'Thanks!',
			'valid_until' => $date,
		);
	}

	private function in_days( int $days ): string {
		return wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS );
	}

	private function render( int $id ): string {
		ob_start();
		QuoteEditor::render( $this->repository->get( $id ) );
		return (string) ob_get_clean();
	}

	public function test_new_quote_shows_shop_price_and_empty_price_input() {
		list( $id, $line_ids ) = $this->quote();
		$html                  = $this->render( $id );
		$this->assertStringContainsString( wc_price( 12.5 ), $html );
		$this->assertStringContainsString( wc_price( 3 ), $html );
		foreach ( $line_ids as $line_id ) {
			$this->assertStringContainsString( 'name="lines[' . $line_id . '][price]" value=""', $html );
		}
		$this->assertStringContainsString( 'Send quote', $html );
		$this->assertStringContainsString( 'value="' . $this->in_days( Settings::expiry_days() ) . '"', $html );
	}

	public function test_send_stores_snapshot_and_expiry_in_store_zone_and_fires_once() {
		update_option( 'timezone_string', 'America/Toronto' );
		list( $id, $line_ids ) = $this->quote();
		$date                  = $this->in_days( 14 );

		$result = QuoteActions::process( 'perfquote_send', $id, $this->form( $line_ids, array( '10', '2.5' ), $date ) );

		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertSame( 'Quote sent to nora@example.com.', $result['message'] );
		$quote    = $this->repository->get( $id );
		$expected = ( new \DateTimeImmutable( $date . ' 23:59:59', new \DateTimeZone( 'America/Toronto' ) ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$this->assertSame( 'sent', $quote['status'] );
		$this->assertSame( $expected, $quote['expires_gmt'] );
		$this->assertSame( get_woocommerce_currency(), $quote['currency'] );
		$this->assertSame( wc_prices_include_tax() ? 1 : 0, $quote['prices_include_tax'] );
		$this->assertNotEmpty( $quote['token_hash'] );
		$this->assertNotEmpty( $quote['sent_gmt'] );
		$this->assertSame( 'Thanks!', $quote['store_note'] );
		$lines = $this->repository->lines( $id );
		$this->assertSame( 7, $lines[0]['stock_snapshot'] );
		$this->assertNull( $lines[1]['stock_snapshot'] );
		$this->assertEquals( 10, (float) $lines[0]['unit_price'] );
		$this->assertEquals( 2.5, (float) $lines[1]['unit_price'] );
		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( 'perfquote=', $this->sent[0] );
	}

	/**
	 * Bad input for a send, and the notice it gives.
	 *
	 * @return array<string,array{0:array<int,string>,1:int,2:string,3:bool}>
	 */
	public function bad_sends(): array {
		return array(
			'missing price on line 2' => array( array( '10', '' ), 1, 'Line 2: enter a quoted price.', true ),
			'negative price'          => array( array( '-1', '2' ), 1, 'Line 1: enter a price of 0 or more.', true ),
			'date yesterday'          => array( array( '10', '2' ), -1, 'Valid until must be today or later.', true ),
			'no quote page'           => array( array( '10', '2' ), 14, 'Choose a quote page on the Settings tab first.', false ),
		);
	}

	/**
	 * A bad send gives its notice and changes nothing.
	 *
	 * @dataProvider bad_sends
	 *
	 * @param array<int,string> $prices Prices per line.
	 * @param int               $days   Valid until, days from today.
	 * @param string            $notice Expected notice.
	 * @param bool              $page   Whether a quote page is chosen.
	 */
	public function test_bad_send_names_the_field_and_changes_nothing( array $prices, int $days, string $notice, bool $page ) {
		if ( ! $page ) {
			Settings::save( array( 'quote_page' => 0 ) );
			Settings::flush();
		}
		list( $id, $line_ids ) = $this->quote();
		$before                = array( $this->repository->get( $id ), $this->repository->lines( $id ) );

		$result = QuoteActions::process( 'perfquote_send', $id, $this->form( $line_ids, $prices, $this->in_days( $days ) ) );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( $notice, $result['message'] );
		$this->assertSame( $before, array( $this->repository->get( $id ), $this->repository->lines( $id ) ) );
		$this->assertCount( 0, $this->sent );
	}

	public function test_send_again_replaces_the_token() {
		list( $id, $line_ids ) = $this->quote();
		$form                  = $this->form( $line_ids, array( '10', '2' ), $this->in_days( 3 ) );
		QuoteActions::process( 'perfquote_send', $id, $form );
		$result = QuoteActions::process( 'perfquote_send', $id, $form );

		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertCount( 2, $this->sent );
		$tokens = new TokenService( $this->repository );
		parse_str( (string) wp_parse_url( $this->sent[0], PHP_URL_QUERY ), $old );
		parse_str( (string) wp_parse_url( $this->sent[1], PHP_URL_QUERY ), $new );
		$this->assertNull( $tokens->find( $old['perfquote'] ) );
		$this->assertSame( $id, $tokens->find( $new['perfquote'] )['id'] );
	}

	private function reminded( int $id ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT reminded FROM ' . Lifecycle::quotes_table() . ' WHERE id = %d', $id ) );
	}

	public function test_send_again_clears_reminded_and_save_keeps_it() {
		list( $id, $line_ids ) = $this->quote();
		$form                  = $this->form( $line_ids, array( '10', '2' ), $this->in_days( 3 ) );
		QuoteActions::process( 'perfquote_send', $id, $form );
		$this->repository->update( $id, array( 'reminded' => '2026-01-02 03:04:05' ) );

		QuoteActions::process( 'perfquote_save', $id, $form );
		$this->assertSame( '2026-01-02 03:04:05', $this->reminded( $id ), 'Save leaves it alone' );

		$result = QuoteActions::process( 'perfquote_send', $id, $form );
		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertNull( $this->reminded( $id ), 'a re-sent quote may be reminded once again' );
	}

	public function test_send_works_on_a_table_not_yet_migrated() {
		SchemaFixture::to_v01();
		list( $id, $line_ids ) = $this->quote();
		$result                = QuoteActions::process( 'perfquote_send', $id, $this->form( $line_ids, array( '10', '2' ), $this->in_days( 3 ) ) );
		$status                = $this->repository->get( $id )['status'];
		SchemaFixture::to_current();

		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertSame( 'sent', $status );
		$this->assertCount( 1, $this->sent );
	}

	public function test_save_stores_without_sending_and_remove_drops_a_line() {
		list( $id, $line_ids ) = $this->quote();

		$form = $this->form( $line_ids, array( '10', '' ), '' );

		$form['lines'][ $line_ids[1] ]['remove'] = '1';

		$result = QuoteActions::process( 'perfquote_save', $id, $form );

		$this->assertSame( 'Quote saved.', $result['message'] );
		$this->assertSame( 'new', $this->repository->get( $id )['status'] );
		$this->assertCount( 1, $this->repository->lines( $id ) );
		$this->assertCount( 0, $this->sent );
	}

	public function test_send_refused_for_a_deleted_product() {
		list( $id, $line_ids ) = $this->quote();
		wc_get_product( $this->repository->lines( $id )[1]['product_id'] )->delete( true );

		$result = QuoteActions::process( 'perfquote_send', $id, $this->form( $line_ids, array( '10', '2' ), $this->in_days( 3 ) ) );

		$this->assertStringContainsString( 'no longer exists: remove the line or close the quote.', $result['message'] );
		$this->assertStringContainsString( '(deleted)', $this->render( $id ) );
		$this->assertSame( 'new', $this->repository->get( $id )['status'] );
	}

	/**
	 * Decline and close move the status and keep the token, so the link says the quote is no longer available.
	 *
	 * @testWith ["perfquote_decline", "declined", "Quote declined."]
	 *           ["perfquote_close", "closed", "Quote closed."]
	 *
	 * @param string $action The action.
	 * @param string $status The status after it.
	 * @param string $notice The notice.
	 */
	public function test_decline_and_close_keep_the_token( string $action, string $status, string $notice ) {
		list( $id, $line_ids ) = $this->quote();
		QuoteActions::process( 'perfquote_send', $id, $this->form( $line_ids, array( '10', '2' ), $this->in_days( 3 ) ) );
		$hash = $this->repository->get( $id )['token_hash'];

		$result = QuoteActions::process( $action, $id, array() );

		$this->assertSame( $notice, $result['message'] );
		$this->assertSame( $status, $this->repository->get( $id )['status'] );
		$this->assertSame( $hash, $this->repository->get( $id )['token_hash'] );
	}

	public function test_accepted_quote_is_read_only_and_refuses_every_action() {
		list( $id, $line_ids ) = $this->quote();
		$this->repository->update( $id, array( 'status' => 'accepted' ) );
		$html = $this->render( $id );

		foreach ( array( 'type="number"', 'type="date"', 'type="checkbox"', '<textarea' ) as $input ) {
			$this->assertStringNotContainsString( $input, $html );
		}
		$this->assertStringNotContainsString( 'type="submit"', $html );
		foreach ( QuoteActions::ACTIONS as $action ) {
			$result = QuoteActions::process( $action, $id, $this->form( $line_ids, array( '10', '2' ), $this->in_days( 3 ) ) );
			$this->assertFalse( $result['ok'], $action );
		}
		$this->assertSame( 'accepted', $this->repository->get( $id )['status'] );
		$this->assertNull( $this->repository->lines( $id )[0]['unit_price'] );
	}

	public function test_print_link_is_absent_until_every_line_is_priced_and_then_shows_for_any_status() {
		list( $id, $line_ids ) = $this->quote();
		$this->assertStringNotContainsString( 'action=perfquote_print', $this->render( $id ) );

		$prices = array();
		foreach ( $line_ids as $line_id ) {
			$prices[ $line_id ] = array( 'unit_price' => '5.00' );
		}
		$this->repository->update_lines( $id, $prices );
		$html = $this->render( $id );
		$this->assertStringContainsString( 'target="_blank"', $html );
		$this->assertStringContainsString( 'action=perfquote_print', $html );
		$this->assertStringContainsString( 'quote=' . $id, $html );
		$this->assertStringContainsString( wp_create_nonce( 'perfquote_print_' . $id ), $html );

		$this->repository->update( $id, array( 'status' => 'sent' ) );
		$html = $this->render( $id );
		$this->assertStringContainsString( 'action=perfquote_print', $html );
		$this->assertStringContainsString( 'target="_blank"', $html );
	}
}
