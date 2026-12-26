import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// The main flow (SPEC §12 quote-to-paid.spec, F5): a sent quote's link, the quoted prices, a US billing address,
// accept, order-pay with tax and shipping, pay by check, the order received page; the order keeps the quoted totals.
type Setup = { quote: number; link: string; subtotal: number };

let setup: Setup;

function pathOf( link: string ): string {
	const url = new URL( link );
	return url.pathname + url.search;
}

function lastLine( out: string ): string {
	return out.trim().split( '\n' ).pop() ?? '';
}

test.describe( 'Quote to paid order', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeAll( () => {
		const out = testsCli( 'wp eval-file wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/accept-setup.php' );
		setup = JSON.parse( out.slice( out.indexOf( '{' ) ) );
	} );

	test( 'the shopper accepts a sent quote and pays the order at the quoted prices', async ( { page } ) => {
		const response = await page.goto( pathOf( setup.link ) );
		expect( response?.headers()[ 'referrer-policy' ] ).toBe( 'no-referrer' );
		expect( response?.headers()[ 'cache-control' ] ).toContain( 'no-store' );

		const accept = page.locator( '.perfquote-accept' );
		await expect( accept.locator( '.perfquote-lines' ) ).toContainText( '12.50' );
		await expect( accept ).toContainText( 'Thanks for asking.' );
		await expect( accept ).toContainText( 'Valid until' );

		const shipTo = page.locator( '#shipping_address_1' );
		const toggle = page.getByLabel( 'Ship to a different address?' );
		await expect( shipTo ).toBeHidden();
		await toggle.check();
		await expect( shipTo ).toBeVisible();
		await toggle.uncheck();
		await expect( shipTo ).toBeHidden();

		await page.locator( '#billing_country' ).selectOption( 'US' );
		await page.locator( '#billing_first_name' ).fill( 'Ada' );
		await page.locator( '#billing_last_name' ).fill( 'Buyer' );
		await page.locator( '#billing_address_1' ).fill( '1 Market Street' );
		await page.locator( '#billing_city' ).fill( 'San Francisco' );
		const state = page.locator( '#billing_state' );
		if ( ( await state.evaluate( ( el ) => el.tagName ) ) === 'SELECT' ) {
			await state.selectOption( 'CA' );
		} else {
			await state.fill( 'CA' );
		}
		await page.locator( '#billing_postcode' ).fill( '94103' );
		await page.locator( '#billing_phone' ).fill( '5550100' );
		await page.locator( '#billing_email' ).fill( 'buyer@example.com' );
		await page.getByRole( 'button', { name: 'Accept and continue' } ).click();

		await expect( page ).toHaveURL( /order-pay/ );
		const totals = page.locator( '#order_review' );
		await expect( totals ).toContainText( 'Shipping' );
		await expect( totals ).toContainText( /Tax/i );

		await page.locator( '#payment_method_cheque' ).check();
		const terms = page.locator( '#terms' );
		if ( await terms.count() ) {
			await terms.check();
		}
		await page.locator( '#place_order' ).click();
		await expect( page ).toHaveURL( /order-received/ );
		await expect( page.locator( 'main' ) ).toContainText( 'Your order has been received.' );

		const subtotal = lastLine(
			testsCli(
				`wp eval '$q = ( new Performant\\RequestAQuote\\Quote\\Repository() )->get( ${ setup.quote } ); echo wc_get_order( (int) $q["order_id"] )->get_subtotal();'`
			)
		);
		expect( Number( subtotal ) ).toBeCloseTo( setup.subtotal, 2 );
	} );
} );
