import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { mailCalls, mailLogger, testsCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, no-email (SPEC §7 Must never 10, §9 Mail\QuoteEmails): in the main flow (a shopper's
// request, the shop manager pricing and sending it) the only messages are "New quote request" to the
// shop's address and "Your quote" to the quote's email; the store's message holds no accept link. The
// test-only mu-plugin tests/e2e/fixtures/mail-logger.php short-circuits every wp_mail() on pre_wp_mail,
// so nothing is sent, and notes each call.
const SHOPPER = 'no.email.shopper@example.com';

function pathOf( link: string ): string {
	const url = new URL( link );
	return url.pathname + url.search;
}

test.describe( 'Org pain suite: no email', () => {
	test.describe.configure( { timeout: 300_000 } );

	let setup: { simple: string; quote: string };

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		const out = testsCli( 'wp eval-file wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/catalog-setup.php' );
		setup = JSON.parse( out.slice( out.indexOf( '{' ) ) );
		// As form.spec: no order-attribution cookies, a form token that is old enough, no rate-limit counters left.
		testsCli( 'wp option update woocommerce_feature_order_attribution_enabled no' );
		testsCli( 'wp transient delete --all' );
		testsCli( 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/form-clock.php wp-content/mu-plugins/perfquote-form-clock.php' );
		mailLogger( 'on' );
	} );

	test.afterAll( () => {
		mailLogger( 'off' );
		testsCli( 'rm -f wp-content/mu-plugins/perfquote-form-clock.php' );
		testsCli( 'wp option update woocommerce_feature_order_attribution_enabled yes' );
	} );

	test( 'request, price and send make only the two emails SPEC names', async ( { browser, page } ) => {
		mailCalls();
		const shopEmail = testsCli( 'wp eval "echo Performant\\RequestAQuote\\Settings::shop_email();"' ).trim().split( '\n' ).pop();

		// The shopper asks for a quote.
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const shopper = await visitor.newPage();
		await shopper.goto( pathOf( setup.simple ) );
		await shopper.evaluate( () => localStorage.removeItem( 'perfquote_list' ) );
		await shopper.locator( '.perfquote-add' ).first().click();
		await expect( shopper.locator( '.perfquote-notice' ).first() ).toContainText( 'Added to your quote.' );
		await shopper.goto( pathOf( setup.quote ) );
		await shopper.getByLabel( 'Your name' ).fill( 'Nora Shopper' );
		await shopper.getByLabel( 'Email', { exact: true } ).fill( SHOPPER );
		await expect( shopper.locator( 'input[name="form_token"]' ) ).not.toHaveValue( '' );
		await shopper.locator( '.perfquote-send' ).click();
		await expect( shopper.locator( '.perfquote-status' ) ).toHaveText( 'Request sent' );
		await visitor.close();

		// The shop manager prices it and sends it.
		await page.goto( `/wp-admin/admin.php?page=perfquote&s=${ encodeURIComponent( SHOPPER ) }` );
		await page.locator( 'table.wp-list-table tbody tr', { hasText: SHOPPER } ).getByRole( 'link' ).first().click();
		const prices = page.locator( 'input.perfquote-price' );
		await expect( prices.first() ).toBeVisible();
		for ( let i = 0; i < ( await prices.count() ); i++ ) {
			await prices.nth( i ).fill( '9.50' );
		}
		await page.getByRole( 'button', { name: 'Send quote' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( `Quote sent to ${ SHOPPER }.` );

		const calls = mailCalls();
		console.table( calls.map( ( call ) => ( { subject: call.subject, to: call.to.join( ',' ), accept_link: call.accept_link } ) ) );
		const request = calls.filter( ( call ) => /New quote request/.test( call.subject ) );
		const ready = calls.filter( ( call ) => /^Your quote from /.test( call.subject ) );
		expect( calls.length, 'exactly two messages, and no other (SPEC §7 Must never 10)', ).toBe( 2 );
		expect( request ).toHaveLength( 1 );
		expect( request[ 0 ].to, 'the store message goes to the shop address only' ).toEqual( [ shopEmail ] );
		expect( request[ 0 ].accept_link, 'the store message holds no accept link' ).toBe( false );
		expect( ready ).toHaveLength( 1 );
		expect( ready[ 0 ].to, 'the quote goes to the quote\'s email only' ).toEqual( [ SHOPPER ] );
		expect( ready[ 0 ].accept_link, 'the shopper\'s message holds the accept link' ).toBe( true );
	} );
} );
