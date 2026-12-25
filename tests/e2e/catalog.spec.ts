import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// F1: Add to quote keeps the list in the browser; the click sends nothing to the site and sets no cookie
// (SPEC §12 catalog.spec, Must never 7).
type Setup = { simple: string; variable: string; variation: number; quote: string };

let setup: Setup;

function pathOf( link: string ): string {
	const url = new URL( link );
	return url.pathname + url.search;
}

test.describe( 'Catalog', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeAll( () => {
		const out = testsCli( 'wp eval-file wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/catalog-setup.php' );
		setup = JSON.parse( out.slice( out.indexOf( '{' ) ) );
	} );

	test( 'a quote-only simple product goes into the list with no request and no cookie', async ( { page, context } ) => {
		await page.goto( pathOf( setup.simple ) );
		await page.waitForLoadState( 'load' );
		await context.clearCookies();

		await expect( page.locator( '.single_add_to_cart_button' ) ).toHaveCount( 0 );
		await expect( page.locator( '.woocommerce-Price-amount' ) ).toHaveCount( 0 );
		const button = page.locator( '.perfquote-add' );
		await expect( button ).toHaveCount( 1 );

		const requests: string[] = [];
		page.on( 'request', ( request ) => requests.push( request.url() ) );
		await button.click();
		await expect( page.locator( '.perfquote-notice' ) ).toContainText( 'Added to your quote.' );
		await expect( page.locator( '.perfquote-notice a' ) ).toHaveAttribute( 'href', setup.quote );
		await page.waitForTimeout( 500 );
		expect( requests ).toEqual( [] );

		const list = JSON.parse( ( await page.evaluate( () => localStorage.getItem( 'perfquote_list' ) ) ) ?? '[]' );
		const id = Number( await button.getAttribute( 'data-product' ) );
		expect( list ).toEqual( [ { p: id, v: 0, q: 1 } ] );
		expect( await context.cookies() ).toEqual( [] );
	} );

	test( 'a variable product asks for options, then adds the chosen variation', async ( { page } ) => {
		await page.goto( pathOf( setup.variable ) );
		await page.waitForLoadState( 'load' );
		await page.evaluate( () => localStorage.removeItem( 'perfquote_list' ) );

		// Related products may have buttons of their own: use the one with the product's options.
		const box = page.locator( '.perfquote-button' ).filter( { has: page.locator( 'select.perfquote-attr' ) } );
		const button = box.locator( '.perfquote-add' );
		await button.click();
		await expect( box.locator( '.perfquote-notice' ) ).toHaveText( 'Please choose product options first.' );

		await box.locator( 'select.perfquote-attr' ).first().selectOption( 'S' );
		await button.click();
		await expect( box.locator( '.perfquote-notice' ) ).toContainText( 'Added to your quote.' );

		const list = JSON.parse( ( await page.evaluate( () => localStorage.getItem( 'perfquote_list' ) ) ) ?? '[]' );
		expect( list ).toEqual( [ { p: Number( await button.getAttribute( 'data-product' ) ), v: setup.variation, q: 1 } ] );
	} );
} );
