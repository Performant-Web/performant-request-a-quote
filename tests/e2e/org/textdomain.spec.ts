import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, readDebugLog, siteLanguage, testsCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, textdomain (QUALITY §3): in German, the admin, our screen and a product page log no
// "translation loading … triggered too early" notice for our domain: we translate nothing before `init`.
// WordPress loads a domain just in time only when a translation file exists, so the spec brings a
// test-only one (tests/e2e/fixtures/performant-request-a-quote-de_DE.l10n.php); the Quotes heading in
// German shows it was used. Untranslatable strings are PHPCS's i18n sniffs' job.
const DOMAIN = 'performant-request-a-quote';

test.describe( 'Org pain suite: text domain', () => {
	let product = '/';

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		const out = testsCli( 'wp eval-file wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/catalog-setup.php' );
		const setup = JSON.parse( out.slice( out.indexOf( '{' ) ) ) as { simple: string };
		const url = new URL( setup.simple );
		product = url.pathname + url.search;
		siteLanguage( 'de_DE' );
	} );

	test.afterAll( () => siteLanguage( 'en_US' ) );

	test( 'no early text-domain loading of ours in a non-English locale', async ( { browser, page } ) => {
		clearDebugLog();

		await page.goto( '/wp-admin/index.php' );
		await page.goto( '/wp-admin/admin.php?page=perfquote' );
		await expect( page.getByRole( 'heading', { level: 1, name: 'Angebote' } ), 'our strings are translated' ).toBeVisible();

		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const shopper = await visitor.newPage();
		await shopper.goto( product );
		await shopper.goto( '/' );
		await visitor.close();

		const early = readDebugLog()
			.split( '\n' )
			.filter( ( line ) => line.includes( '_load_textdomain_just_in_time' ) && line.includes( `<code>${ DOMAIN }</code>` ) );
		expect( early, 'translations of ours loaded before init' ).toEqual( [] );
	} );
} );
