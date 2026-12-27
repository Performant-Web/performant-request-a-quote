<?php
/**
 * Admin\Diagnostics: the Copy diagnostics block and the Site Health section (SPEC §9, CORE C8).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Admin\Diagnostics;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.NamingConventions.PrefixAllGlobals -- Test setup on our own tables.
/**
 * Diagnostics: what the block holds, and what it never does.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		global $wpdb;
		Lifecycle::install();
		$wpdb->query( 'DELETE FROM ' . Lifecycle::lines_table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::quotes_table() );
		delete_option( 'perfquote_state' );
		delete_option( Settings::KEY );
		Settings::flush();
	}

	public function tear_down() {
		delete_option( Settings::KEY );
		Settings::flush();
		parent::tear_down();
	}

	public function test_text_holds_versions_settings_and_no_problems_on_a_clean_site() {
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'Plugin version: ' . PERFQUOTE_VERSION, $text );
		$this->assertStringContainsString( 'perfquote_db_version: ' . Lifecycle::DB_VERSION, $text );
		foreach ( array( 'button', 'quote_page', 'expiry_days', 'retention_months', 'reminder_days', 'keep_data', 'shop_email' ) as $key ) {
			$this->assertStringContainsString( $key . ': ', $text );
		}
		$this->assertStringContainsString( 'Problems: none', $text );
	}

	public function test_no_address_appears() {
		( new Repository() )->create(
			array(
				'name'     => 'Sam',
				'email'    => 'sam@example.com',
				'currency' => 'USD',
			),
			array()
		);
		Settings::save( array( 'shop_email' => 'shop@example.org' ) );
		Settings::flush();
		$text = Diagnostics::text();
		$this->assertStringNotContainsString( 'sam@example.com', $text );
		$this->assertStringNotContainsString( 'shop@example.org', $text );
		$this->assertStringContainsString( 'shop_email: set', $text );
	}

	public function test_a_database_error_cause_appears_under_problems() {
		Lifecycle::set_state( 'db_error', 'Disk full' );
		$this->assertStringContainsString( 'Problems: The quote tables could not be created or updated: Disk full', Diagnostics::text() );
	}

	public function test_site_health_gets_a_section_with_the_same_fields() {
		Diagnostics::register();
		$info = apply_filters( 'debug_information', array() );
		$this->assertSame( 'Performant Request a Quote', $info['performant-request-a-quote']['label'] );
		$this->assertSame( Diagnostics::fields(), $info['performant-request-a-quote']['fields'] );
	}

	public function test_building_the_text_makes_no_http_request() {
		$requests = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'blocked', 'Blocked.' );
			}
		);
		Diagnostics::text();
		$this->assertSame( 0, $requests );
	}
}
