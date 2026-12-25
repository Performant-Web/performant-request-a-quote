<?php
/**
 * Test-only: a New quote of two of the quote lab's products and a published quote page, for screen.spec's editor
 * flow. `wp eval-file <this file>`; prints the quote id as JSON.
 *
 * @package Performant\RequestAQuote
 */

use Performant\RequestAQuote\Settings;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;

require_once dirname( __DIR__, 2 ) . '/fixtures/StoreFixture.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/QuoteFixture.php';

StoreFixture::seed();

$perfquote_page = get_page_by_path( 'perfquote-e2e-quote' );
$perfquote_page = $perfquote_page ? $perfquote_page->ID : wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Quote',
		'post_name'    => 'perfquote-e2e-quote',
		'post_content' => '<!-- wp:performant-request-a-quote/quote-page /-->',
	)
);
Settings::save( array( 'quote_page' => $perfquote_page ) );

echo wp_json_encode( array( 'quote' => QuoteFixture::create( 2, 'new', array( 'email' => 'editor.screen@example.com' ) ) ) );
