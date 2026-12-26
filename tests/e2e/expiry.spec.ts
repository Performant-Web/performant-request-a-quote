import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// SPEC §12 expiry.spec, F6, Must never 4: a pay page opened before expiry refuses payment after it, no gateway
// is called, and the daily job then cancels the order and releases its stock.
type Setup = { order: number; quote: number; pay_url: string; product: number; stock_before: number | null };

const PLUGIN = 'wp-content/plugins/performant-request-a-quote';
let setup: Setup;

function pathOf( link: string ): string {
	const url = new URL( link );
	return url.pathname + url.search;
}

function wpEval( code: string ): string {
	const out = testsCli( `wp eval '${ code }'` );
	return out.trim().split( '\n' ).pop() ?? '';
}

function orderState(): { status: string; method: string; paid: string } {
	return JSON.parse(
		wpEval(
			`$o = wc_get_order( ${ setup.order } ); echo wp_json_encode( array( "status" => $o->get_status(), "method" => $o->get_payment_method(), "paid" => (string) $o->get_date_paid() ) );`
		)
	);
}

test.describe( 'Expiry', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeAll( () => {
		const out = testsCli( `wp eval-file ${ PLUGIN }/tests/e2e/fixtures/expiry-setup.php` );
		setup = JSON.parse( out.slice( out.indexOf( '{' ) ) );
	} );

	test( 'a pay page opened before expiry refuses payment after it, then the daily job cancels and releases stock', async ( { page } ) => {
		await page.goto( pathOf( setup.pay_url ) );
		await expect( page.locator( '#place_order' ) ).toBeEnabled();
		await expect( page.locator( 'main' ) ).not.toContainText( 'This quote has expired' );

		const past = '$t = time() - 60; $o = wc_get_order( %ORDER% ); $o->update_meta_data( "_perfquote_expires", $t ); $o->save();'
			+ ' ( new Performant\\RequestAQuote\\Quote\\Repository() )->update( %QUOTE%, array( "expires_gmt" => gmdate( "Y-m-d H:i:s", $t ) ) );';
		wpEval( past.replace( '%ORDER%', String( setup.order ) ).replace( '%QUOTE%', String( setup.quote ) ) );

		await page.locator( '#payment_method_cheque' ).check();
		const terms = page.locator( '#terms' );
		if ( await terms.count() ) {
			await terms.check();
		}
		await page.locator( '#place_order' ).click();
		await expect( page.locator( 'main' ) ).toContainText( 'This quote has expired' );
		await expect( page ).not.toHaveURL( /order-received/ );

		const refused = orderState();
		expect( refused.status ).toBe( 'pending' );
		expect( refused.method ).toBe( '' );
		expect( refused.paid ).toBe( '' );

		// Opened fresh after expiry: the same message and no Place order button.
		await page.goto( pathOf( setup.pay_url ) );
		await expect( page.locator( 'main' ) ).toContainText( 'This quote has expired' );
		await expect( page.locator( '#place_order' ) ).toHaveCount( 0 );

		testsCli( 'wp cron event run perfquote_daily' );
		expect( orderState().status ).toBe( 'cancelled' );
		const quoteStatus = wpEval( `$q = ( new Performant\\RequestAQuote\\Quote\\Repository() )->get( ${ setup.quote } ); echo $q["status"];` );
		expect( quoteStatus ).toBe( 'expired' );
		const stock = wpEval( `echo wc_get_product( ${ setup.product } )->get_stock_quantity();` );
		expect( Number( stock ) ).toBe( setup.stock_before );
	} );
} );
