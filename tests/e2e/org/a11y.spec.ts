import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, accessibility (QUALITY §3, SPEC §12 screen.spec, F9): axe-core on the Quotes list (with
// quotes and empty), the editor of a New quote and the Settings tab, failing on any violation of impact
// serious or critical. Moderate and minor ones are attached to the report, not failed on.
//
// axe-core is injected from node_modules (the dev image's copy), not through @axe-core/playwright:
// calling axe.run() ourselves is all the wrapper would do, and it needs no new dependency.
//
// Only our part of the page is checked: #wpbody-content, without WordPress core's chrome around it
// (admin bar, admin menu, footer), which isn't ours to fix.
const SCREEN = '/wp-admin/admin.php?page=perfquote';
const AXE = require.resolve( 'axe-core/axe.min.js' );
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const FAIL_ON = [ 'serious', 'critical' ];
const REPO = 'Performant\\RequestAQuote\\Quote\\Repository';

type Violation = { id: string; impact: string | null; help: string; nodes: string[] };

function clearQuotes(): void {
	testsCli( `wp eval '$r = new ${ REPO }(); $ids = array_column( $r->list( array( "per_page" => 100 ) )["rows"], "id" ); while ( $ids ) { $r->delete( $ids ); $ids = array_column( $r->list( array( "per_page" => 100 ) )["rows"], "id" ); }'` );
}

async function axeViolations( page: Page ): Promise< Violation[] > {
	await page.addScriptTag( { path: AXE } );
	return page.evaluate( async ( tags ) => {
		// @ts-expect-error axe is the global the injected script defines.
		const results = await window.axe.run( { include: [ [ '#wpbody-content' ] ] }, { runOnly: { type: 'tag', values: tags } } );
		return results.violations.map( ( v: { id: string; impact: string | null; help: string; nodes: { target: string[] }[] } ) => ( {
			id: v.id,
			impact: v.impact,
			help: v.help,
			nodes: v.nodes.map( ( node ) => node.target.join( ' ' ) ),
		} ) );
	}, TAGS );
}

async function expectAccessible( page: Page, name: string ): Promise< void > {
	const violations = await axeViolations( page );
	await test.info().attach( `axe-${ name }`, { body: JSON.stringify( violations, null, '\t' ), contentType: 'application/json' } );
	const blocking = violations.filter( ( v ) => FAIL_ON.includes( v.impact ?? '' ) );
	expect( blocking, `serious or critical axe violations on ${ name }` ).toEqual( [] );
}

test.describe( 'Org pain suite: accessibility', () => {
	let quote = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		clearQuotes();
		const out = testsCli( 'wp eval-file wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/editor-setup.php' );
		quote = ( JSON.parse( out.slice( out.indexOf( '{' ) ) ) as { quote: number } ).quote;
	} );

	test.afterAll( () => clearQuotes() );

	test( 'the Quotes list, with quotes', async ( { page } ) => {
		await page.goto( SCREEN );
		await expect( page.locator( 'table.wp-list-table' ) ).toBeVisible();
		await expectAccessible( page, 'quotes-list' );
	} );

	test( 'the editor of a New quote', async ( { page } ) => {
		await page.goto( `${ SCREEN }&quote=${ quote }` );
		await expect( page.locator( 'input.perfquote-price' ).first() ).toBeVisible();
		await expectAccessible( page, 'quote-editor' );
	} );

	test( 'the Settings tab', async ( { page } ) => {
		await page.goto( `${ SCREEN }&tab=settings` );
		await expect( page.getByRole( 'button', { name: 'Save changes' } ) ).toBeVisible();
		await expectAccessible( page, 'settings' );
	} );

	test( 'the Quotes list, empty', async ( { page } ) => {
		clearQuotes();
		await page.goto( SCREEN );
		await expect( page.locator( '.perfquote-empty' ) ).toHaveText( 'No quote requests yet.' );
		await expectAccessible( page, 'quotes-list-empty' );
	} );
} );
