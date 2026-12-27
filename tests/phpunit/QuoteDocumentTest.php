<?php
/**
 * Accept\QuoteDocument: the print view of a quote on its accept page (SPEC §9, §10, F10).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Accept\AcceptPage;
use Performant\RequestAQuote\Accept\AcceptView;
use Performant\RequestAQuote\Accept\QuoteDocument;
use Performant\RequestAQuote\Frontend\QuotePage;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\TokenService;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.NonceVerification, WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride.Prohibited -- Tests set $_GET and reset the asset globals.

/**
 * Covers QuoteDocument.
 */
class QuoteDocumentTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		Lifecycle::install();
		StoreFixture::tax( false );
		StoreFixture::seed();
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles']  = null;
	}

	public function tear_down() {
		$_GET                  = array();
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles']  = null;
		AcceptPage::$headers   = array();
		remove_filter( 'wp_robots', 'wp_robots_no_robots' );
		parent::tear_down();
	}

	/**
	 * A Sent quote with prices, a note, an expiry and a token.
	 *
	 * @param int                 $lines Number of lines.
	 * @param array<string,mixed> $quote Columns.
	 * @return array{0:int,1:string} Quote id and token.
	 */
	private function sent( int $lines = 3, array $quote = array() ): array {
		$id     = QuoteFixture::create( $lines );
		$repo   = new Repository();
		$prices = array();
		foreach ( $repo->lines( $id ) as $line ) {
			$prices[ $line['id'] ] = array( 'unit_price' => '12.50' );
		}
		$repo->update_lines( $id, $prices );
		$repo->update(
			$id,
			$quote + array(
				'status'      => 'sent',
				'store_note'  => 'Thanks for asking',
				'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$token = ( new TokenService( $repo ) )->issue( $id );
		$this->assertIsString( $token );
		return array( $id, $token );
	}

	/**
	 * The quote row.
	 *
	 * @param int $id Quote id.
	 * @return array<string,mixed>
	 */
	private function quote( int $id ): array {
		$quote = ( new Repository() )->get( $id );
		$this->assertIsArray( $quote );
		return $quote;
	}

	public function test_the_document_holds_store_name_lines_shipping_note_expiry_and_tax_note_and_no_token() {
		list( $id, $token ) = $this->sent( 3, array( 'shipping_amount' => '7.25' ) );
		$quote              = $this->quote( $id );
		$html               = QuoteDocument::html( $quote );

		$this->assertStringStartsWith( '<div class="perfquote-document">', $html );
		$this->assertStringContainsString( esc_html( get_bloginfo( 'name' ) ), $html );
		$this->assertStringContainsString( 'Quote #' . $id, $html );
		foreach ( ( new Repository() )->lines( $id ) as $line ) {
			$this->assertStringContainsString( '<td>' . esc_html( $line['name'] ) . '</td><td>' . (int) $line['quantity'] . '</td>', $html );
			$this->assertStringContainsString( wp_kses_post( wc_price( 12.5 * (int) $line['quantity'], array( 'currency' => $quote['currency'] ) ) ), $html );
		}
		$this->assertStringContainsString( '12.50', $html );
		$this->assertStringContainsString( '7.25', $html );
		$this->assertStringContainsString( 'Thanks for asking', $html );
		$this->assertStringContainsString( 'Valid until', $html );
		$this->assertStringContainsString( 'Prices exclude tax; tax is calculated for your address.', $html );
		$this->assertStringNotContainsString( $token, $html );
		$this->assertStringNotContainsString( (string) $quote['token_hash'], $html );
		$this->assertStringNotContainsString( 'perfquote=', $html );

		( new Repository() )->update(
			$id,
			array(
				'prices_include_tax' => 1,
				'shipping_amount'    => null,
			)
		);
		$html = QuoteDocument::html( $this->quote( $id ) );
		$this->assertStringContainsString( 'Prices include tax.', $html );
		$this->assertStringContainsString( 'Shipping and tax are calculated for your address on the next page.', $html );
	}

	public function test_store_name_and_tax_note_are_print_only() {
		list( $id ) = $this->sent();
		$html       = QuoteDocument::html( $this->quote( $id ) );
		$this->assertSame( 2, substr_count( $html, 'perfquote-print-only' ) );
	}

	public function test_the_accept_page_shows_the_document_and_a_hidden_button_only_for_a_sent_quote() {
		list( $id, $token ) = $this->sent();
		$html               = AcceptPage::render( $token );
		$this->assertStringContainsString( QuoteDocument::html( $this->quote( $id ) ), $html );
		$this->assertStringContainsString( '<button type="button" class="button wp-element-button perfquote-print" hidden>Print or save this quote</button>', $html );
		$this->assertLessThan( strpos( $html, 'perfquote-accept-form' ), strpos( $html, 'perfquote-print"' ) );

		list( $declined, $declined_token ) = $this->sent();
		( new Repository() )->update( $declined, array( 'status' => 'declined' ) );
		list( $closed, $closed_token ) = $this->sent();
		( new Repository() )->update( $closed, array( 'status' => 'closed' ) );
		list( , $expired_token ) = $this->sent( 3, array( 'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );

		foreach ( array( $declined_token, $closed_token, $expired_token, str_repeat( 'A', 43 ), 'bad token<>' ) as $gone ) {
			$html = AcceptPage::render( $gone );
			$this->assertSame( AcceptPage::generic(), $html );
			$this->assertStringNotContainsString( 'perfquote-document', $html );
			$this->assertStringNotContainsString( 'perfquote-print', $html );
		}
	}

	public function test_the_print_style_and_script_are_added_within_budget_only_for_a_sent_quote() {
		list( , $token )           = $this->sent();
		$_GET[ AcceptPage::QUERY ] = $token;
		QuotePage::render();

		$style  = implode( '', (array) wp_styles()->get_data( QuotePage::HANDLE, 'after' ) );
		$script = implode( '', (array) wp_scripts()->get_data( 'perfquote-print', 'after' ) );
		$this->assertStringContainsString( '@media print', $style );
		$this->assertLessThanOrEqual( 1024, strlen( $style ) );
		$this->assertStringContainsString( 'window.print()', $script );
		$this->assertLessThanOrEqual( 205, strlen( $script ) );
		$this->assertTrue( wp_script_is( 'perfquote-print', 'enqueued' ) );

		$GLOBALS['wp_scripts']     = null;
		$GLOBALS['wp_styles']      = null;
		$_GET[ AcceptPage::QUERY ] = str_repeat( 'A', 43 );
		QuotePage::render();
		$this->assertEmpty( wp_styles()->get_data( QuotePage::HANDLE, 'after' ) );
		$this->assertFalse( wp_script_is( 'perfquote-print', 'registered' ) );
	}

	public function test_the_document_adds_no_query_and_prints_a_hundred_lines() {
		global $wpdb;
		list( $id ) = $this->sent( 10 );
		$quote      = $this->quote( $id );
		AcceptView::quote( $quote );
		QuoteDocument::html( $quote );

		$before = $wpdb->num_queries;
		AcceptView::quote( $quote );
		$view   = $wpdb->num_queries - $before;
		$before = $wpdb->num_queries;
		QuoteDocument::html( $quote );
		$this->assertSame( $view, $wpdb->num_queries - $before );

		list( $big ) = $this->sent( 100 );
		$html        = QuoteDocument::html( $this->quote( $big ) );
		$this->assertSame( 100, substr_count( $html, '<tr><td>' ) );
	}
}
