import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// F2: the quote page lists what the shopper added and sends the request form; no cookie, no outside host
// (SPEC §12 form.spec, Must never 7).
type Setup = { simple: string; quote: string };

let setup: Setup;
const ATTRIBUTION = 'woocommerce_feature_order_attribution_enabled';
const MISSING = '__missing__';
let attribution = MISSING; // The option's value before this spec, restored in afterAll.

function pathOf( link: string ): string {
	const url = new URL( link );
	return url.pathname + url.search;
}

function quoteCount(): number {
	const out = testsCli(
		'wp eval "echo ( new Performant\\RequestAQuote\\Quote\\Repository() )->count();"'
	);
	return Number( out.trim().split( '\n' ).pop() );
}

test.describe( 'Request form', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeAll( () => {
		const out = testsCli( 'wp eval-file wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/catalog-setup.php' );
		setup = JSON.parse( out.slice( out.indexOf( '{' ) ) );
		// Strict cookie check: WooCommerce's order attribution (sbjs_* cookies) is switched off for this run, and the
		// token route answers with an older token so the form needs no real wait (tests/e2e/fixtures/form-clock.php).
		const found = /attribution=(\S*)/.exec( testsCli( `echo "attribution=$( wp option get ${ ATTRIBUTION } 2>/dev/null || echo ${ MISSING } )"` ) );
		attribution = found ? found[ 1 ] : MISSING;
		testsCli( `wp option update ${ ATTRIBUTION } no` );
		testsCli( 'wp transient delete --all' ); // clears the perfquote_rl_* counters, so reruns are not rate-limited
		testsCli( `mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/form-clock.php wp-content/mu-plugins/perfquote-form-clock.php` );
	} );

	test.afterAll( () => {
		testsCli( 'rm -f wp-content/mu-plugins/perfquote-form-clock.php' );
		// Put the option back as this spec found it: its value, or no option at all.
		if ( /^[a-z]+$/.test( attribution ) ) {
			testsCli( `wp option update ${ ATTRIBUTION } ${ attribution }` );
		} else {
			testsCli( `wp option delete ${ ATTRIBUTION }` );
		}
	} );

	test( 'an empty list says so and cannot be sent', async ( { page } ) => {
		await page.goto( pathOf( setup.quote ) );
		await page.evaluate( () => localStorage.removeItem( 'perfquote_list' ) );
		await page.reload();
		await expect( page.locator( '.perfquote-list' ) ).toHaveText( 'Your quote list is empty.' );
		await expect( page.locator( '.perfquote-send' ) ).toBeDisabled();
	} );

	test( 'the shopper sends the list and one New quote is stored', async ( { page, context } ) => {
		const site = new URL( setup.quote ).origin;
		const foreign: string[] = [];
		page.on( 'request', ( request ) => {
			// A blob: URL (WordPress's own scripts) carries the page's origin.
			const url = request.url().replace( /^blob:/, '' );
			if ( ! url.startsWith( 'data:' ) && new URL( url ).origin !== site ) {
				foreign.push( request.url() );
			}
		} );

		await page.goto( pathOf( setup.simple ) );
		await page.evaluate( () => localStorage.removeItem( 'perfquote_list' ) );
		const name = ( await page.locator( 'h1.product_title, h1.wp-block-post-title' ).first().textContent() )?.trim() ?? '';
		await page.locator( '.perfquote-add' ).first().click();
		await expect( page.locator( '.perfquote-notice' ).first() ).toContainText( 'Added to your quote.' );

		await page.goto( pathOf( setup.quote ) );
		await expect( page.locator( '.perfquote-lines' ) ).toContainText( name );

		const before = quoteCount();
		await page.getByLabel( 'Your name' ).fill( 'Sam Shopper' );
		await page.getByLabel( 'Email', { exact: true } ).fill( 'sam.form@example.com' );
		await expect( page.locator( 'input[name="form_token"]' ) ).not.toHaveValue( '' );
		await page.locator( '.perfquote-send' ).click();

		await expect( page.locator( '.perfquote-status' ) ).toHaveText( 'Request sent' );
		expect( await page.evaluate( () => localStorage.getItem( 'perfquote_list' ) ) ).toBeNull();
		expect( quoteCount() ).toBe( before + 1 );
		expect( await context.cookies() ).toEqual( [] );
		expect( foreign ).toEqual( [] );
	} );
} );
