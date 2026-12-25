<?php
/**
 * Frontend\QuotePage: the form, the no-JavaScript fallback and the page's creation (F1, F2, §14).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Frontend\QuotePage;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Request\SpamGuard;
use Performant\RequestAQuote\Settings;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WC_Product_Simple;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.NonceVerification, WordPress.NamingConventions.PrefixAllGlobals -- Tests set $_GET and $_POST directly.

/**
 * Covers QuotePage on the quote lab's store.
 */
class QuotePageTest extends WP_UnitTestCase {

	/**
	 * Store fixture ids.
	 *
	 * @var array<string,mixed>
	 */
	private $ids;

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		Lifecycle::install();
		$this->ids = StoreFixture::seed();
		QuotePage::register();
		QuotePage::$no_cache = false;
		Settings::save( array( 'quote_page' => 0 ) );
	}

	public function tear_down() {
		$_GET  = array();
		$_POST = array();
		parent::tear_down();
	}

	public function test_shortcode_and_block_print_the_same_form_for_everyone() {
		$guest = do_shortcode( '[perfquote_page]' );
		$this->assertSame( $guest, render_block( array( 'blockName' => QuotePage::BLOCK ) + parse_blocks( '<!-- wp:' . QuotePage::BLOCK . ' /-->' )[0] ) );

		$this->assertStringContainsString( 'name="' . ( new SpamGuard() )->honeypot_name() . '"', $guest );
		$this->assertStringContainsString( 'name="form_token" value=""', $guest );
		$this->assertStringContainsString( 'name="action" value="perfquote_request"', $guest );
		$this->assertStringContainsString( 'Your quote list is empty.', $guest );
		$this->assertStringNotContainsString( 'nonce', $guest );
		$this->assertFalse( QuotePage::$no_cache );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( $guest, do_shortcode( '[perfquote_page]' ) );
		$this->assertTrue( wp_script_is( QuotePage::HANDLE, 'enqueued' ) );
	}

	public function test_product_query_prints_the_line_and_a_valid_token_uncached() {
		$_GET['product'] = (string) $this->ids['simple'];
		$html            = do_shortcode( '[perfquote_page]' );

		$this->assertStringContainsString( 'name="lines[0][product_id]" value="' . $this->ids['simple'] . '"', $html );
		$this->assertStringContainsString( esc_html( wc_get_product( $this->ids['simple'] )->get_name() ), $html );
		$this->assertMatchesRegularExpression( '/name="form_token" value="(\d+\.[0-9a-f]{64})"/', $html );
		$this->assertTrue( QuotePage::$no_cache );

		preg_match( '/name="form_token" value="([^"]+)"/', $html, $m );
		$input = array( 'form_token' => $m[1] );
		$this->assertSame( '', ( new SpamGuard() )->check( $input, 'shopper@example.com', '', time() + 3 ) );
	}

	public function test_nopriv_post_stores_a_quote_and_redirects_with_the_status() {
		$page = QuotePage::ensure();
		$this->assertSame( 0, $this->count_quotes() );

		$location = $this->post( $this->valid_post() );
		$this->assertSame( add_query_arg( 'perfquote_result', 'sent', get_permalink( $page ) ), $location );
		$this->assertSame( 1, $this->count_quotes() );

		$spam = $this->valid_post();
		$spam[ ( new SpamGuard() )->honeypot_name() ] = 'bot';
		$spam['email']                                = 'other@example.com';
		$this->assertStringContainsString( 'perfquote_result=refused', $this->post( $spam ) );
		$this->assertSame( 1, $this->count_quotes() );
	}

	public function test_result_status_maps_to_the_form_handler_text() {
		$_GET['perfquote_result'] = 'sent';
		$this->assertStringContainsString( 'Request sent', do_shortcode( '[perfquote_page]' ) );
		$_GET['perfquote_result'] = '<script>';
		$this->assertStringNotContainsString( 'perfquote-result', do_shortcode( '[perfquote_page]' ) );
	}

	public function test_flagged_product_save_creates_one_page() {
		$plain = new WC_Product_Simple();
		QuotePage::after_product_save( $plain );
		$this->assertSame( 0, (int) Settings::get( 'quote_page' ) );

		$flagged = new WC_Product_Simple();
		$flagged->update_meta_data( '_perfquote_only', 'yes' );
		$before = $this->count_pages();
		QuotePage::after_product_save( $flagged );
		QuotePage::after_product_save( $flagged );

		$id = (int) Settings::get( 'quote_page' );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( $before + 1, $this->count_pages() );
		$page = get_post( $id );
		$this->assertSame( 'publish', $page->post_status );
		$this->assertSame( 'Request a quote', $page->post_title );
		$this->assertTrue( has_block( QuotePage::BLOCK, $page ) );
	}

	/**
	 * A valid no-JavaScript post for the simple product, with a token old enough.
	 *
	 * @return array<string,mixed>
	 */
	private function valid_post(): array {
		return array(
			'action'     => 'perfquote_request',
			'name'       => 'Sam Shopper',
			'email'      => 'sam@example.com',
			'note'       => '',
			'form_token' => ( new SpamGuard() )->issue_token( time() - 5 ),
			'lines'      => array(
				array(
					'product_id'   => (string) $this->ids['simple'],
					'variation_id' => '0',
					'quantity'     => '1',
				),
			),
		);
	}

	/**
	 * Run the admin-post action and return where it redirects.
	 *
	 * @param array<string,mixed> $post Posted fields.
	 */
	private function post( array $post ): string {
		$_POST = wp_slash( $post );
		$catch = static function ( $location ) {
			throw new \RuntimeException( (string) $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test signal, never printed.
		};
		add_filter( 'wp_redirect', $catch );
		try {
			do_action( 'admin_post_nopriv_perfquote_request' );
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $catch );
		}
		$this->fail( 'No redirect.' );
	}

	private function count_quotes(): int {
		return ( new Repository() )->count();
	}

	private function count_pages(): int {
		$args = array(
			'post_type'   => 'page',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		);
		return count( get_posts( $args ) );
	}
}
