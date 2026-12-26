import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// F3: WooCommerce → Quotes lists the quotes, filters by status and searches (SPEC §12 screen.spec).
const REPO = 'Performant\\RequestAQuote\\Quote\\Repository';

function php( code: string ): string {
	return testsCli( `wp eval '${ code }'` );
}

function clearQuotes(): void {
	php( `$r = new ${ REPO }(); $ids = array_column( $r->list( array( "per_page" => 100 ) )["rows"], "id" ); while ( $ids ) { $r->delete( $ids ); $ids = array_column( $r->list( array( "per_page" => 100 ) )["rows"], "id" ); }` );
}

function addQuote( name: string, email: string, status = 'new' ): void {
	php(
		`$r = new ${ REPO }(); $id = $r->create( array( "name" => "${ name }", "email" => "${ email }", "currency" => "USD" ), array() ); if ( "new" !== "${ status }" ) { $r->update( $id, array( "status" => "${ status }" ) ); }`
	);
}

test.describe.serial( 'Quotes screen', () => {
	test.afterAll( () => clearQuotes() );

	test( 'an empty store says no quote requests yet', async ( { page } ) => {
		clearQuotes();
		await page.goto( '/wp-admin/admin.php?page=perfquote' );
		await expect( page.locator( '.perfquote-empty' ) ).toHaveText( 'No quote requests yet.' );
	} );

	test( 'the list shows quotes, filters by New and searches by email', async ( { page } ) => {
		addQuote( 'Nora New', 'nora.screen@example.com' );
		addQuote( 'Sam Sent', 'sam.screen@example.com', 'sent' );

		await page.goto( '/wp-admin/index.php' );
		// WooCommerce → Quotes is in the menu; WooCommerce's own submenu may be a flyout, so follow its link.
		const link = page.locator( '#adminmenu a[href="admin.php?page=perfquote"]' );
		await expect( link ).toHaveCount( 1 );
		await page.goto( '/wp-admin/' + ( await link.getAttribute( 'href' ) ) );
		const table = page.locator( 'table.wp-list-table' );
		await expect( table ).toContainText( 'nora.screen@example.com' );
		await expect( table ).toContainText( 'sam.screen@example.com' );

		await page.locator( '.subsubsub a', { hasText: 'New' } ).click();
		await expect( table ).toContainText( 'nora.screen@example.com' );
		await expect( table ).not.toContainText( 'sam.screen@example.com' );

		await page.goto( '/wp-admin/admin.php?page=perfquote' );
		await page.locator( '#perfquote-search-search-input' ).fill( 'sam.screen@example.com' );
		await page.locator( '#search-submit' ).click();
		await expect( table ).toContainText( 'sam.screen@example.com' );
		await expect( table ).not.toContainText( 'nora.screen@example.com' );
	} );

	// F4: the main flow of the editor.
	test( 'a shop manager prices a New quote and sends it', async ( { page } ) => {
		const { quote } = JSON.parse(
			testsCli( 'wp eval-file wp-content/plugins/performant-request-a-quote/tests/e2e/fixtures/editor-setup.php' )
		);
		await page.goto( `/wp-admin/admin.php?page=perfquote&quote=${ quote }` );
		const prices = page.locator( 'input.perfquote-price' );
		await expect( prices ).toHaveCount( 2 );
		await prices.nth( 0 ).fill( '12.50' );
		await prices.nth( 1 ).fill( '4' );
		await page.getByRole( 'button', { name: 'Send quote' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Quote sent to editor.screen@example.com.' );
		await expect( page.locator( '.perfquote-status' ) ).toHaveText( 'Sent' );

		await page.goto( '/wp-admin/admin.php?page=perfquote&s=editor.screen%40example.com' );
		const row = page.locator( 'table.wp-list-table tbody tr', { hasText: 'editor.screen@example.com' } );
		await expect( row ).toContainText( 'Sent' );
	} );

	// F9: the Settings tab saves.
	test( 'a shop manager changes the quote expiry on the Settings tab', async ( { page } ) => {
		try {
			await page.goto( '/wp-admin/admin.php?page=perfquote' );
			await page.locator( '.nav-tab', { hasText: 'Settings' } ).click();
			const expiry = page.getByLabel( 'Quotes are valid for' );
			await expiry.fill( '30' );
			await page.getByRole( 'button', { name: 'Save changes' } ).click();
			await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
			await page.reload();
			await expect( page.getByLabel( 'Quotes are valid for' ) ).toHaveValue( '30' );
		} finally {
			php( 'Performant\\RequestAQuote\\Settings::save( array( "expiry_days" => 14 ) );' );
		}
	} );
} );

