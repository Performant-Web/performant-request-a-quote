import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// The main flow (SPEC §12 quote-to-paid.spec, F5, F6): a sent quote's link, the quoted prices, a US billing address,
// accept, order-pay with tax and shipping, pay by check, the order received page; the order keeps the quoted totals.
// It runs once with the classic and once with the block cart and checkout, HPOS on; with the block checkout a normal
// purchase of a non-quote product is unchanged.
type Mode = 'classic' | 'block';
type Setup = {
	quote: number;
	link: string;
	subtotal: number;
	mode: string;
	hpos: string;
	simple: number;
	price: number;
	checkout: string;
};

const FIXTURE = 'wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/accept-setup.php';

function pathOf( link: string ): string {
	const url = new URL( link );
	return url.pathname + url.search;
}

function lastLine( out: string ): string {
	return out.trim().split( '\n' ).pop() ?? '';
}

function runSetup( mode: Mode | 'restore' ): string {
	return testsCli( `wp eval-file ${ FIXTURE } ${ mode }` );
}

async function fillOrSelect( page: Page, selector: string, value: string ): Promise< void > {
	const field = page.locator( selector );
	if ( ( await field.evaluate( ( el ) => el.tagName ) ) === 'SELECT' ) {
		await field.selectOption( value );
	} else {
		await field.fill( value );
	}
}

async function acceptAndPay( page: Page, setup: Setup ): Promise< void > {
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
	await fillOrSelect( page, '#billing_state', 'CA' );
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
}

/** A guest buys the quote lab's simple product through the block cart and checkout; returns the order id. */
async function buyThroughBlocks( page: Page, setup: Setup ): Promise< number > {
	await page.goto( `/?add-to-cart=${ setup.simple }` );
	await page.goto( pathOf( setup.checkout ) );
	await expect( page.locator( '.wp-block-woocommerce-checkout' ) ).toBeVisible();

	await page.locator( '#email' ).fill( 'buyer@example.com' );
	await fillOrSelect( page, '#shipping-country', 'US' );
	await page.locator( '#shipping-first_name' ).fill( 'Ada' );
	await page.locator( '#shipping-last_name' ).fill( 'Buyer' );
	await page.locator( '#shipping-address_1' ).fill( '1 Market Street' );
	await page.locator( '#shipping-city' ).fill( 'San Francisco' );
	await fillOrSelect( page, '#shipping-state', 'CA' );
	await page.locator( '#shipping-postcode' ).fill( '94103' );
	const phone = page.locator( '#shipping-phone' );
	if ( await phone.count() ) {
		await phone.fill( '5550100' );
	}

	// With Check payments the only gateway, the block shows no radio for it; with others, pick it.
	await expect( page.locator( '.wc-block-checkout__payment-method' ) ).toContainText( /check/i );
	const cheque = page.locator( 'input[type="radio"][value="cheque"]' );
	if ( await cheque.count() ) {
		await cheque.check();
	}
	await page.locator( '.wc-block-components-checkout-place-order-button' ).click();
	await expect( page ).toHaveURL( /order-received/, { timeout: 30_000 } );
	return Number( /order-received\/(\d+)/.exec( page.url() )?.[ 1 ] ?? new URL( page.url() ).searchParams.get( 'order-received' ) );
}

for ( const mode of [ 'classic', 'block' ] as const ) {
	test.describe( `Quote to paid order, ${ mode } checkout`, () => {
		test.describe.configure( { mode: 'serial' } );
		test.use( { storageState: { cookies: [], origins: [] } } );

		let setup: Setup;

		test.beforeAll( () => {
			const out = runSetup( mode );
			setup = JSON.parse( out.slice( out.indexOf( '{' ) ) );
			expect( setup.mode ).toBe( mode );
			expect( setup.hpos ).toBe( 'yes' );
		} );

		test.afterAll( () => {
			runSetup( 'restore' );
		} );

		test( 'the shopper accepts a sent quote and pays the order at the quoted prices', async ( { page } ) => {
			await acceptAndPay( page, setup );
		} );

		if ( mode === 'block' ) {
			test( 'a normal purchase of a non-quote product through the block checkout is unchanged', async ( { page } ) => {
				const order = await buyThroughBlocks( page, setup );
				expect( order ).toBeGreaterThan( 0 );
				const out = lastLine(
					testsCli(
						`wp eval '$o = wc_get_order( ${ order } ); echo wp_json_encode( array( "subtotal" => (float) $o->get_subtotal(), "shipping" => (float) $o->get_shipping_total(), "tax" => (float) $o->get_total_tax(), "total" => (float) $o->get_total(), "method" => $o->get_payment_method(), "quote" => $o->get_meta( "_perfquote_quote_id" ) ) );'`
					)
				);
				const bought = JSON.parse( out );
				expect( bought.method ).toBe( 'cheque' );
				expect( bought.subtotal ).toBeCloseTo( setup.price, 2 );
				// The fixture's US Standard flat rate is 10.00; the US rate is 10% on the product and on shipping.
				expect( bought.shipping ).toBeCloseTo( 10, 2 );
				expect( bought.tax ).toBeCloseTo( ( setup.price + 10 ) * 0.1, 2 );
				expect( bought.total ).toBeCloseTo( bought.subtotal + bought.shipping + bought.tax, 2 );
				expect( bought.quote ).toBe( '' );
			} );
		}
	} );
}
