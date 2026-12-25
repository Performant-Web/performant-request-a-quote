<?php
/**
 * Seeds the dev site: bin/dev wp eval-file wp-content/plugins/performant-request-a-quote/tests/fixtures/seed.php
 *
 * @package Performant\RequestAQuote
 */

use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;

if ( ! class_exists( 'WooCommerce' ) ) {
	WP_CLI::error( 'WooCommerce is not active.' ); // Exits with 1.
}

require_once __DIR__ . '/StoreFixture.php';

$perfquote_ids = StoreFixture::seed();
StoreFixture::tax( true );
WP_CLI::success( 'Quote lab seeded: ' . wp_json_encode( $perfquote_ids ) );
