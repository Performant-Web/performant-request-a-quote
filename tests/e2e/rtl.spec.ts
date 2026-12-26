import { test, expect, type Locator } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// F1 and P5 (SPEC §12 rtl.spec): in a right-to-left locale the quote list, the request form and the Add to quote
// button render without overlap. Bounding boxes only: no screenshot baseline to maintain.
// tests/e2e/fixtures/rtl-locale.php makes WordPress read its locale as RTL; the dev image cannot download a real
// RTL language pack.
type Setup = { simple: string; variable: string; variation: number; quote: string };

type Box = { x: number; y: number; width: number; height: number };

let setup: Setup;

function pathOf( link: string ): string {
	const url = new URL( link );
	return url.pathname + url.search;
}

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

test.describe( 'Right-to-left layout', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeAll( () => {
		const out = testsCli( 'wp eval-file wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/catalog-setup.php' );
		setup = JSON.parse( out.slice( out.indexOf( '{' ) ) );
		testsCli( 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/rtl-locale.php wp-content/mu-plugins/perfquote-rtl-locale.php' );
	} );

	test.afterAll( () => {
		testsCli( 'rm -f wp-content/mu-plugins/perfquote-rtl-locale.php' );
	} );

	test( 'the quote list and the request form render without overlap', async ( { page } ) => {
		await page.goto( pathOf( setup.simple ) );
		await page.locator( '.perfquote-add' ).click();
		await expect( page.locator( '.perfquote-notice' ) ).toContainText( 'Added to your quote.' );

		await page.goto( pathOf( setup.variable ) );
		const box = page.locator( '.perfquote-button' ).filter( { has: page.locator( 'select.perfquote-attr' ) } );
		await box.locator( 'select.perfquote-attr' ).first().selectOption( 'S' );
		await box.locator( '.perfquote-add' ).click();
		await expect( box.locator( '.perfquote-notice' ) ).toContainText( 'Added to your quote.' );

		await page.goto( pathOf( setup.quote ) );
		await expect( page.locator( '.perfquote-remove' ) ).toHaveCount( 2 );
		await expect( page.locator( 'html' ) ).toHaveAttribute( 'dir', 'rtl' );

		for ( const row of await page.locator( 'table.perfquote-lines tbody tr' ).all() ) {
			const parts = [
				await boxOf( row.locator( 'td' ).first() ),
				await boxOf( row.locator( 'input[type="number"]' ) ),
				await boxOf( row.locator( '.perfquote-remove' ) ),
			];
			for ( let i = 0; i < parts.length; i++ ) {
				for ( let j = i + 1; j < parts.length; j++ ) {
					expect( overlaps( parts[ i ], parts[ j ] ), `list row parts ${ i } and ${ j }` ).toBe( false );
				}
			}
		}

		const fields = page.locator( '.perfquote-form .perfquote-field' );
		await expect( fields ).toHaveCount( 3 );
		for ( const field of await fields.all() ) {
			const label = await boxOf( field.locator( 'label' ) );
			const control = await boxOf( field.locator( 'input, textarea' ) );
			expect( overlaps( label, control ), 'a form label and its field' ).toBe( false );
		}
	} );

	test( 'the Add to quote button does not overlap the title or the price', async ( { page } ) => {
		await page.goto( pathOf( setup.simple ) );
		const button = await boxOf( page.locator( '.perfquote-button' ).filter( { has: page.locator( '.perfquote-add' ) } ) );

		// A quote-only product shows no price, so only the title and a price that is rendered are compared.
		for ( const selector of [ '.product_title', '.price' ] ) {
			const target = page.locator( selector ).first();
			if ( await target.isVisible() ) {
				expect( overlaps( button, await boxOf( target ) ), `the button and ${ selector }` ).toBe( false );
			}
		}
	} );
} );
