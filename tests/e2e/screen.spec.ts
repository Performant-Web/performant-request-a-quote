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
} );
