import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';
import { submitLoginForm } from '../utils/login';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
// Public by design (SPEC §9 Hooks and REST): the two form routes are the exception to the refusal checks.
const REST: string[] = [ '/performant-quote/v1/request', '/performant-quote/v1/token' ];
const AJAX: string[] = [];
// The two form posts are public by design (SPEC §9: the request form, the emailed accept link; each checks its own
// nonce or token). The rest need manage_woocommerce and a nonce.
const ADMIN_POST_PUBLIC = [ 'perfquote_accept', 'perfquote_request' ];
const ADMIN_POST_ADMIN = [ 'perfquote_close', 'perfquote_decline', 'perfquote_print', 'perfquote_save', 'perfquote_send', 'perfquote_settings' ];
const ADMIN_POST: string[] = [
	...ADMIN_POST_PUBLIC.map( ( action ) => `admin_post_nopriv_${ action }` ),
	...[ ...ADMIN_POST_PUBLIC, ...ADMIN_POST_ADMIN ].sort().map( ( action ) => `admin_post_${ action }` ),
].sort();
// The nonce action of each admin-only post: the settings form's own, the print link's (QuoteDocument::nonce_action),
// or the quote's (QuoteActions::nonce_action).
const nonceAction = ( action: string ) =>
	'perfquote_settings' === action ? action : 'perfquote_print' === action ? 'perfquote_print_1' : 'perfquote_quote_1';

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string; counts: { quotes: number; our_options: number } };

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test( 'the two public routes do only what SPEC §9 says', async ( { page, browser, baseURL } ) => {
		const probe = async () =>
			( await ( await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' ) ).json() ) as Probe;
		const before = ( await probe() ).counts;
		const anon = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const token = await anon.request.get( '/?rest_route=/performant-quote/v1/token' );
		expect( token.status() ).toBe( 200 );
		expect( token.headers()[ 'cache-control' ] ).toContain( 'no-store' );
		const missing = await anon.request.post( '/?rest_route=/performant-quote/v1/request', {
			data: { name: 'A', email: 'a@example.com', lines: [ { product_id: 1, quantity: 1 } ] },
		} );
		expect( missing.status(), 'no form_token' ).toBe( 400 );
		await anon.close();
		expect( ( await probe() ).counts, 'nothing was written' ).toEqual( before );
	} );

	test( 'the admin-only posts refuse anonymous users, subscribers and a missing or wrong nonce', async ( { page, browser, baseURL, requestUtils } ) => {
		const probe = async ( client: typeof page.request, nonceFor = '' ) =>
			( await ( await client.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ nonceFor }` ) ).json() ) as Probe;
		const before = ( await probe( page.request ) ).counts;
		const post = ( client: typeof page.request, action: string, nonce?: string ) =>
			client.post( '/wp-admin/admin-post.php', {
				form: { action, quote: '1', ...( undefined === nonce ? {} : { _wpnonce: nonce } ) },
				maxRedirects: 0,
			} );

		const anon = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		for ( const action of ADMIN_POST_ADMIN ) {
			const response = await post( anon.request, action, 'wrong' );
			expect( response.status(), `${ action }: anonymous is not redirected back with a result` ).not.toBe( 303 );
		}
		await anon.close();

		for ( const action of ADMIN_POST_ADMIN ) {
			expect( ( await post( page.request, action ) ).status(), `${ action }: no nonce` ).toBe( 403 );
			expect( ( await post( page.request, action, 'wrong' ) ).status(), `${ action }: wrong nonce` ).toBe( 403 );
		}

		const login = `perfquote-sub-${ Date.now() }`;
		const user = await requestUtils.createUser( { username: login, email: `${ login }@example.com`, password: 'subscriber-pass', roles: [ 'subscriber' ] } );
		const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		try {
			await submitLoginForm( await context.newPage(), login, 'subscriber-pass' );
			for ( const action of ADMIN_POST_ADMIN ) {
				const nonce = ( await probe( context.request, nonceAction( action ) ) ).nonce;
				expect( nonce, `${ action }: the subscriber has their own nonce` ).not.toBe( '' );
				expect( ( await post( context.request, action, nonce ) ).status(), `${ action }: a subscriber with a valid nonce` ).toBe( 403 );
			}
		} finally {
			await context.close();
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
		}
		expect( ( await probe( page.request ) ).counts, 'nothing was written' ).toEqual( before );
	} );
} );
