<?php
/**
 * Test-only: a Sent quote that expires in two days, so the daily job's reminder (3 days by default) is due, for
 * reminder.spec. `wp eval-file <this file>` prints quote and email as JSON. `wp eval-file <this file> restore <id>`
 * deletes that quote again.
 *
 * @package Performant\RequestAQuote
 */

use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Tests\Fixtures\QuoteFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;

require_once dirname( __DIR__, 2 ) . '/fixtures/StoreFixture.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/QuoteFixture.php';

$perfquote_mode = isset( $args[0] ) ? (string) $args[0] : 'setup';
$perfquote_repo = new Repository();

if ( 'restore' === $perfquote_mode ) {
	$perfquote_repo->delete( array( (int) ( $args[1] ?? 0 ) ) );
	return;
}

StoreFixture::seed();

$perfquote_email = 'reminder.shopper@example.com';
$perfquote_quote = QuoteFixture::create( 1, 'new', array( 'name' => 'Reminder Shopper', 'email' => $perfquote_email ) );
foreach ( $perfquote_repo->lines( $perfquote_quote ) as $perfquote_line ) {
	$perfquote_repo->update_lines( $perfquote_quote, array( $perfquote_line['id'] => array( 'unit_price' => '12.50' ) ) );
}
$perfquote_repo->update(
	$perfquote_quote,
	array(
		'status'      => 'sent',
		'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS ),
	)
);

echo wp_json_encode(
	array(
		'quote' => $perfquote_quote,
		'email' => $perfquote_email,
	)
);
