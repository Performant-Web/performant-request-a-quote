import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { mailCalls, mailLogger, testsCli } from './utils/debug-log';

// SPEC §12 reminder.spec, F11 (v0.2): a Sent quote that expires within the reminder days gets one reminder from
// the daily job, to the quote's email only and with no accept link; a second run sends nothing more; the Quotes
// screen and the quote show no error.
const PLUGIN = 'wp-content/plugins/performant-request-a-quote';
let setup: { quote: number; email: string };

// The mail is matched by its subject's quote number: earlier specs can leave other quotes due for a reminder too.
function ourMail( calls: { subject: string }[] ) {
	return calls.filter( ( call ) => new RegExp( `^Your quote #${ setup.quote } ` ).test( call.subject ) );
}

test.describe( 'Expiry reminder', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( () => {
		const out = testsCli( `wp eval-file ${ PLUGIN }/tests/e2e/fixtures/reminder-setup.php` );
		setup = JSON.parse( out.slice( out.indexOf( '{' ) ) );
		mailLogger( 'on' );
	} );

	test.afterAll( () => {
		mailLogger( 'off' );
		if ( setup ) {
			testsCli( `wp eval-file ${ PLUGIN }/tests/e2e/fixtures/reminder-setup.php restore ${ setup.quote }` );
		}
	} );

	test( 'the daily job sends one reminder, a second run sends none, and the Quotes screen shows no error', async ( { page } ) => {
		testsCli( 'wp cron event run perfquote_daily' );
		const first = ourMail( mailCalls() );
		expect( first, 'one reminder for the quote' ).toHaveLength( 1 );
		expect( first[ 0 ].to, 'the quote\'s email only' ).toEqual( [ setup.email ] );
		expect( first[ 0 ].accept_link, 'the reminder holds no accept link' ).toBe( false );

		testsCli( 'wp cron event run perfquote_daily' );
		expect( ourMail( mailCalls() ), 'a second run sends no second reminder' ).toHaveLength( 0 );

		// No shop-manager user exists in the fixtures; the default page is the logged-in admin, who has manage_woocommerce.
		await page.goto( `/wp-admin/admin.php?page=perfquote&s=${ encodeURIComponent( setup.email ) }` );
		const row = page.locator( 'table.wp-list-table tbody tr', { hasText: setup.email } ).first();
		await expect( row ).toContainText( 'Sent' );
		await expect( row ).not.toContainText( 'Reminder not sent' );
		await expect( row ).not.toContainText( 'Email not sent' );

		await page.goto( `/wp-admin/admin.php?page=perfquote&quote=${ setup.quote }` );
		await expect( page.locator( '#wpbody-content .notice-error' ) ).toHaveCount( 0 );
		await expect( page.locator( '#wpbody-content .notice-warning', { hasText: 'not sent' } ) ).toHaveCount( 0 );
	} );
} );
