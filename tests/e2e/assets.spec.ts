import { type APIRequestContext } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// SPEC §12 assets.spec, Must never 8, and §10 row 1: a guest's HTML has no script, style or markup of ours on a
// page without a quote button, list or form. Checked on the HTML itself, not on enqueue state (ButtonTest covers
// that) and not on sizes or queries (ButtonTest, org/frontend-zero). The control pages prove the check can see our
// handles: a quote-only product and the quote page must contain them.
type Setup = { simple: string; variable: string; variation: number; quote: string; simple_id: number; variable_id: number };

const BUTTON_HANDLE = 'perfquote-quote'; // ButtonAndList::HANDLE
const PAGE_HANDLE = 'perfquote-page'; // QuotePage::HANDLE
const QUOTE_ONLY_KEY = '_perfquote_only'; // QuoteOnly::META_KEY

let setup: Setup;
let home: string;
let post: string;
let shop: string;

function pathOf( link: string ): string {
	const url = new URL( link );
	return url.pathname + url.search;
}

function setQuoteOnly( productId: number, on: boolean ): void {
	testsCli( `wp post meta update ${ productId } ${ QUOTE_ONLY_KEY } ${ on ? 'yes' : 'no' } >/dev/null` );
}

async function htmlOf( request: APIRequestContext, path: string ): Promise< string > {
	const response = await request.get( path, { maxRedirects: 0 } );
	expect( response.status(), `status of ${ path }` ).toBe( 200 );
	return response.text();
}

/**
 * Our markup in a page: a script or link tag that names one of our handles or files, a perfquote- class, or our
 * localized data objects. A bare "perfquote" in a link is not ours: the quote page's slug is in the site menu.
 */
function ourMarkup( html: string ): string[] {
	const patterns = [
		/<(script|link)\b[^>]*\b(id|src|href)=["'][^"']*(perfquote|plugins\/performant-request-a-quote\/)/i,
		/\bclass=["'][^"']*\bperfquote-/i,
		/\bperfquote(Text|Page)\b/,
	];
	return patterns.map( ( pattern ) => html.match( pattern )?.[ 0 ] ?? '' ).filter( Boolean );
}

/** Our handle's script or style tag id, with either quote style WordPress prints. */
function handleId( handle: string ): RegExp {
	return new RegExp( `id=["']${ handle }["']` );
}

test.describe( 'Assets: nothing of ours on pages without a button, list or form', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeAll( async ( { requestUtils } ) => {
		const out = testsCli( 'wp eval-file wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/catalog-setup.php' );
		setup = JSON.parse( out.slice( out.indexOf( '{' ) ) );
		// Plain products on the non-button pages: the catalog fixture marks simple and variable quote-only.
		setQuoteOnly( setup.simple_id, false );
		setQuoteOnly( setup.variable_id, false );

		const created = await requestUtils.createPost( { title: 'Assets spec post', content: 'Plain.', status: 'publish' } );
		post = pathOf( created.link );
		home = '/';
		const shopLink = testsCli( 'wp eval \'echo get_permalink( wc_get_page_id( "shop" ) );\'' ).trim().split( '\n' ).pop() ?? '';
		shop = pathOf( shopLink );
	} );

	test.afterAll( () => {
		// Put back the catalog fixture's state: quote-only simple and variable products, quote page, button setting.
		testsCli( 'wp eval-file wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/catalog-setup.php >/dev/null' );
	} );

	test( 'the home page, a post, the shop and a plain product have no script, style or markup of ours', async ( { request } ) => {
		for ( const path of [ home, post, shop, pathOf( setup.simple ) ] ) {
			const html = await htmlOf( request, path );
			expect( ourMarkup( html ), `our markup on ${ path }` ).toEqual( [] );
		}
	} );

	test( 'control: a quote-only product page has our button script and style', async ( { request } ) => {
		setQuoteOnly( setup.simple_id, true );
		const html = await htmlOf( request, pathOf( setup.simple ) );
		expect( html ).toMatch( handleId( `${ BUTTON_HANDLE }-js` ) );
		expect( html ).toMatch( handleId( `${ BUTTON_HANDLE }-css` ) );
	} );

	test( 'control: the quote page has its own script and style', async ( { request } ) => {
		const html = await htmlOf( request, pathOf( setup.quote ) );
		expect( html ).toMatch( handleId( `${ PAGE_HANDLE }-js` ) );
		expect( html ).toMatch( handleId( `${ PAGE_HANDLE }-css` ) );
	} );
} );
