<?php
/**
 * Lifecycle: the v0.1 to v0.2 migration that adds the reminded column (SPEC §9 "v0.2 data", §14 "Upgrade to v0.2").
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Request\FormHandler;
use Performant\RequestAQuote\Request\SpamGuard;
use Performant\RequestAQuote\Tests\Fixtures\SchemaFixture;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test setup on our own tables.

/**
 * Covers SPEC §14 and the C12 migration (CORE).
 */
class MigrationTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		SchemaFixture::to_v01();
	}

	public function tear_down() {
		SchemaFixture::to_current();
		parent::tear_down();
	}

	private function columns(): array {
		global $wpdb;
		return $wpdb->get_col( 'SHOW COLUMNS FROM ' . Lifecycle::quotes_table() );
	}

	private function rows(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . Lifecycle::quotes_table() . ' ORDER BY id', ARRAY_A );
	}

	private function seed_quotes(): void {
		$repository = new Repository();
		foreach ( array( 'Ada', 'Grace' ) as $name ) {
			$repository->create(
				array(
					'name'       => $name,
					'email'      => strtolower( $name ) . '@example.com',
					'note'       => 'Note from ' . $name,
					'currency'   => 'EUR',
					'store_note' => 'Thanks',
				),
				array()
			);
		}
	}

	public function test_a_v01_table_gets_the_column_and_keeps_every_row() {
		$this->seed_quotes();
		$this->assertNotContains( 'reminded', $this->columns() );
		$this->assertTrue( Lifecycle::ready(), 'v0.1 keeps running before the migration' );
		$this->assertFalse( Lifecycle::reminders_ready() );
		$before = $this->rows();

		Lifecycle::maybe_install();

		$this->assertContains( 'reminded', $this->columns() );
		$this->assertSame( 2, (int) get_option( 'perfquote_db_version' ) );
		$this->assertTrue( Lifecycle::reminders_ready() );
		$after = $this->rows();
		$this->assertCount( 2, $after );
		foreach ( $after as $i => $row ) {
			$this->assertNull( $row['reminded'] );
			unset( $row['reminded'] );
			$this->assertSame( $before[ $i ], $row );
		}

		$this->assertSame( '', Lifecycle::install() );
		$this->assertSame( $after, $this->rows() );
		$this->assertArrayNotHasKey( 'db_error', Lifecycle::state() );
	}

	public function test_a_failed_migration_keeps_v01_running_and_is_not_retried() {
		StoreFixture::require_woocommerce( $this );
		$fail = static function ( $query ) {
			return 0 === stripos( ltrim( $query ), 'ALTER TABLE' ) ? 'ALTER TABLE nowhere ADD' : $query;
		};
		add_filter( 'query', $fail, 20 );
		Lifecycle::maybe_install();
		remove_filter( 'query', $fail, 20 );

		$this->assertSame( 1, (int) get_option( 'perfquote_db_version' ) );
		$this->assertNotEmpty( Lifecycle::state()['db_error'] );
		$this->assertTrue( Lifecycle::ready() );
		$this->assertFalse( Lifecycle::reminders_ready() );
		$this->assertNotContains( 'reminded', $this->columns() );

		$ids    = StoreFixture::seed();
		$result = ( new FormHandler( new Repository(), new SpamGuard() ) )->handle(
			array(
				'name'       => 'Ada Lovelace',
				'email'      => 'ada@example.com',
				'note'       => '',
				'form_token' => ( new SpamGuard() )->issue_token( time() - 10 ),
				'lines'      => array(
					array(
						'product_id' => $ids['simple'],
						'quantity'   => 1,
					),
				),
			),
			'5.6.7.8'
		);
		$this->assertSame( 'sent', $result['status'], $result['message'] );

		$calls = 0;
		$count = static function ( $query ) use ( &$calls ) {
			if ( preg_match( '/^\s*(ALTER|CREATE)\s/i', $query ) ) {
				++$calls;
			}
			return $query;
		};
		add_filter( 'query', $count, 1 );
		Lifecycle::maybe_install();
		remove_filter( 'query', $count, 1 );
		$this->assertSame( 0, $calls );
		$this->assertSame( 1, (int) get_option( 'perfquote_db_version' ) );
	}

	/**
	 * Runs only in the multisite PHPUnit run.
	 *
	 * @group ms-required
	 */
	public function test_each_site_migrates_on_its_own_admin_request() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: runs in the multisite PHPUnit step (bin/check --gate), skipped in the single-site run.' );
		}
		global $wpdb;
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		SchemaFixture::to_v01();
		Lifecycle::maybe_install();
		$migrated = array( $this->columns(), Lifecycle::reminders_ready() );
		SchemaFixture::to_current();
		restore_current_blog();
		// The migration's ALTER TABLE committed the test's transaction: remove the site for good.
		wp_delete_site( $site );
		$wpdb->query( 'COMMIT' );

		$this->assertContains( 'reminded', $migrated[0] );
		$this->assertTrue( $migrated[1] );
		$this->assertNotContains( 'reminded', $this->columns() );
		$this->assertSame( 1, (int) get_option( 'perfquote_db_version' ) );
		$this->assertFalse( Lifecycle::reminders_ready() );
	}
}
