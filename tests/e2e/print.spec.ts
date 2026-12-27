import { test, expect, type Locator } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// F10 (SPEC §12 print.spec, §8 F10): the accept page's "Print or save this quote" button shows on a valid link only,
// print media hides the form, the print view keeps the table, the store name and the tax note, JavaScript off shows
// no button, an expired link shows no quote, and a right-to-left print view has no overlapping cells.
// Setup reuses tests/e2e/fixtures/accept-setup.php (classic mode) and rtl-locale.php; no screenshot baselines.
type Setup = { quote: number; link: string; subtotal: number; mode: string; hpos: string; simple: number; price: number; checkout: string };

const FIXTURE = 'wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/accept-setup.php';
const RTL_FIXTURE = 'wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/rtl-locale.php';
const RTL_MU_PLUGIN = 'wp-content/mu-plugins/perfquote-rtl-locale.php';

let setup: Setup;

function pathOf( link: string ): string {
	const url = new URL( link );
	return url.pathname + url.search;
}

function runSetup(): Setup {
	const out = testsCli( `wp eval-file ${ FIXTURE } classic` );
	return JSON.parse( out.slice( out.indexOf( '{' ) ) );
}

// `restore` prints nothing: it only puts the classic cart and checkout pages back.
function restorePages(): void {
	testsCli( `wp eval-file ${ FIXTURE } restore` );
}

type Box = { x: number; y: number; width: number; height: number };

async function boxOf( locator: Locator ): Promise< Box > {
	const box = await locator.boundingBox();
	if ( ! box ) {
		throw new Error( 'the element has no bounding box (it is not rendered)' );
	}
	return box;
}

function overlaps( a: Box, b: Box ): boolean {
	return a.x < b.x + b.width && b.x < a.x + a.width && a.y < b.y + b.height && b.y < a.y + a.height;
}

test.describe( 'Print view of an accept link', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeAll( () => {
		setup = runSetup();
	} );

	test.afterAll( () => {
		// Put the classic cart and checkout pages back, as quote-to-paid.spec does.
		restorePages();
	} );

	test( 'a valid link shows the print button, and clicking it calls window.print once', async ( { page } ) => {
		await page.addInitScript( () => {
			( window as unknown as { printCalls: number } ).printCalls = 0;
			window.print = () => {
				( window as unknown as { printCalls: number } ).printCalls++;
			};
		} );
		await page.goto( pathOf( setup.link ) );

		const button = page.getByRole( 'button', { name: 'Print or save this quote' } );
		await expect( button ).toBeVisible();
		await button.click();

		await expect.poll( () => page.evaluate( () => ( window as unknown as { printCalls: number } ).printCalls ) ).toBe( 1 );
	} );

	test( 'print media hides the form and the button, and keeps the table, the store name and the tax note', async ( { page } ) => {
		await page.goto( pathOf( setup.link ) );
		await page.emulateMedia( { media: 'print' } );

		await expect( page.locator( '.perfquote-accept-form' ) ).toBeHidden();
		await expect( page.locator( '.perfquote-print' ) ).toBeHidden();
		await expect( page.locator( 'table.perfquote-lines' ) ).toBeVisible();
		await expect( page.locator( '.perfquote-store-name' ) ).toBeVisible();
		await expect( page.locator( '.perfquote-tax-note' ) ).toBeVisible();
	} );

	test( 'with JavaScript off there is no button, and print media still shows the table and hides the form', async ( { browser } ) => {
		const context = await browser.newContext( { javaScriptEnabled: false, storageState: { cookies: [], origins: [] } } );
		try {
			const page = await context.newPage();
			await page.goto( pathOf( setup.link ) );
			await expect( page.locator( 'table.perfquote-lines' ) ).toBeVisible();
			await expect( page.locator( '.perfquote-print' ) ).toBeHidden();

			await page.emulateMedia( { media: 'print' } );
			await expect( page.locator( 'table.perfquote-lines' ) ).toBeVisible();
			await expect( page.locator( '.perfquote-accept-form' ) ).toBeHidden();
		} finally {
			await context.close();
		}
	} );
} );

test.describe( 'Print view of an expired accept link', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	let expired: Setup;

	test.beforeAll( () => {
		expired = runSetup();
		// The quote's expiry in the past, set the way expiry.spec sets it: the quote's own date, not a new fixture.
		testsCli(
			`wp eval '( new Performant\\RequestAQuote\\Quote\\Repository() )->update( ${ expired.quote }, array( "expires_gmt" => gmdate( "Y-m-d H:i:s", time() - 60 ) ) );'`
		);
	} );

	test.afterAll( () => {
		restorePages();
	} );

	test( 'an expired link shows no print button and no quote document', async ( { page } ) => {
		await page.goto( pathOf( expired.link ) );

		await expect( page.locator( 'main' ) ).toContainText( 'This quote is no longer available.' );
		await expect( page.locator( '.perfquote-print' ) ).toHaveCount( 0 );
		await expect( page.locator( '.perfquote-document' ) ).toHaveCount( 0 );
	} );
} );

test.describe( 'Right-to-left print view', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeAll( () => {
		setup = runSetup();
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ RTL_FIXTURE } ${ RTL_MU_PLUGIN }` );
	} );

	test.afterAll( () => {
		testsCli( `rm -f ${ RTL_MU_PLUGIN }` );
		restorePages();
	} );

	test( 'the print view has no overlapping cells and the product column is on the right', async ( { page } ) => {
		await page.goto( pathOf( setup.link ) );
		await expect( page.locator( 'html' ) ).toHaveAttribute( 'dir', 'rtl' );
		await page.emulateMedia( { media: 'print' } );

		const rows = await page.locator( 'table.perfquote-lines tbody tr' ).all();
		expect( rows.length ).toBeGreaterThan( 0 );
		for ( const row of rows ) {
			const cells = await Promise.all( ( await row.locator( 'td' ).all() ).map( boxOf ) );
			expect( cells.length ).toBeGreaterThan( 1 );
			for ( let i = 0; i < cells.length; i++ ) {
				for ( let j = i + 1; j < cells.length; j++ ) {
					expect( overlaps( cells[ i ], cells[ j ] ), `cells ${ i } and ${ j } of a row` ).toBe( false );
				}
			}
			// In a right-to-left table the first column sits to the right of the last one.
			expect( cells[ 0 ].x, 'the first column is to the right of the last' ).toBeGreaterThan( cells[ cells.length - 1 ].x );
		}
	} );
} );
