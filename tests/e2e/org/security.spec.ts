import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
// Public by design (SPEC §9 Hooks and REST): the two form routes are the exception to the refusal checks.
const REST: string[] = [ '/performant-quote/v1/request', '/performant-quote/v1/token' ];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [];

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string; counts: { quotes: number; options: number } };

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
} );
