<?php
/**
 * Settings: the perfquote_settings option, its defaults, sanitising save and the developer filters (SPEC §9, F9).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Settings;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Settings on a single site.
 */
class SettingsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Settings::KEY );
		Settings::flush();
	}

	public function tear_down() {
		remove_all_filters( 'perfquote_default_expiry_days' );
		remove_all_filters( 'perfquote_retention_months' );
		remove_all_filters( 'perfquote_reminder_days' );
		delete_option( Settings::KEY );
		Settings::flush();
		parent::tear_down();
	}

	private function stored_option_row_count(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery -- reads the row itself, not through the option cache.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->options WHERE option_name = %s", Settings::KEY ) );
	}

	public function test_defaults_apply_with_no_option_and_reading_writes_nothing() {
		$all = Settings::all();

		$this->assertSame(
			array(
				'button'           => 'quote_only',
				'quote_page'       => 0,
				'expiry_days'      => 14,
				'retention_months' => 24,
				'reminder_days'    => 3,
				'shop_email'       => '',
				'keep_data'        => false,
			),
			$all
		);
		$this->assertSame( get_option( 'admin_email' ), Settings::shop_email() );
		$this->assertSame( 0, $this->stored_option_row_count() );
	}

	public function test_save_stores_sanitised_values() {
		$saved = Settings::save(
			array(
				'button'           => 'all',
				'expiry_days'      => '30',
				'retention_months' => 12,
				'shop_email'       => 'Shop@Example.com',
				'keep_data'        => '1',
			)
		);

		$this->assertIsArray( $saved );
		$this->assertSame( 'all', Settings::get( 'button' ) );
		$this->assertSame( 30, Settings::get( 'expiry_days' ) );
		$this->assertSame( 12, Settings::get( 'retention_months' ) );
		$this->assertSame( 'Shop@Example.com', Settings::shop_email() );
		$this->assertTrue( Settings::get( 'keep_data' ) );
		$this->assertSame( 30, get_option( Settings::KEY )['expiry_days'] );
	}

	public function test_invalid_values_are_refused_and_nothing_is_written() {
		Settings::save( array( 'expiry_days' => 21 ) );
		$before = get_option( Settings::KEY );

		$cases = array(
			'expiry_days'      => array( 0, 366 ),
			'retention_months' => array( 0 ),
			'button'           => array( 'x' ),
			'shop_email'       => array( 'not-an-email' ),
		);

		foreach ( $cases as $field => $values ) {
			foreach ( $values as $value ) {
				$result = Settings::save( array( $field => $value ) );

				$this->assertInstanceOf( WP_Error::class, $result, "$field=$value" );
				$this->assertSame( 'perfquote_invalid_setting', $result->get_error_code() );
				$this->assertSame( $field, $result->get_error_data()['field'] );
				$this->assertSame( $before, get_option( Settings::KEY ), "$field=$value" );
			}
		}
	}

	public function test_reminder_days_default_to_three_and_accept_zero_to_thirty() {
		$this->assertSame( 3, Settings::reminder_days() );

		foreach ( array( 0, 7, 30 ) as $days ) {
			Settings::save( array( 'reminder_days' => $days ) );
			$this->assertSame( $days, Settings::get( 'reminder_days' ) );
		}
		$this->assertSame( 30, get_option( Settings::KEY )['reminder_days'] );
	}

	public function test_reminder_days_refuses_non_numbers_negatives_over_thirty_and_decimals() {
		Settings::save( array( 'reminder_days' => 5 ) );
		$before = get_option( Settings::KEY );

		foreach ( array( 'abc', -1, 31, 2.5 ) as $value ) {
			$result = Settings::save( array( 'reminder_days' => $value ) );

			$this->assertInstanceOf( WP_Error::class, $result, (string) $value );
			$this->assertSame( 'reminder_days', $result->get_error_data()['field'] );
			$this->assertSame( $before, get_option( Settings::KEY ), (string) $value );
		}
	}

	public function test_reminder_days_filter_is_clamped_to_zero_to_thirty() {
		add_filter( 'perfquote_reminder_days', fn() => 99 );
		$this->assertSame( 30, Settings::reminder_days() );

		remove_all_filters( 'perfquote_reminder_days' );
		add_filter( 'perfquote_reminder_days', fn() => -5 );
		$this->assertSame( 0, Settings::reminder_days() );
	}

	public function test_corrupted_option_falls_back_to_defaults() {
		update_option( Settings::KEY, 'junk', false );
		Settings::flush();
		$this->assertSame( 14, Settings::expiry_days() );
		$this->assertSame( 'quote_only', Settings::get( 'button' ) );

		update_option(
			Settings::KEY,
			array(
				'expiry_days' => 'abc',
				'button'      => 'all',
			),
			false
		);
		Settings::flush();
		$this->assertSame( 14, Settings::get( 'expiry_days' ) );
		$this->assertSame( 'all', Settings::get( 'button' ) );
	}

	public function test_filters_change_expiry_and_retention_and_are_clamped() {
		add_filter( 'perfquote_default_expiry_days', fn() => 45 );
		add_filter( 'perfquote_retention_months', fn() => 6 );
		$this->assertSame( 45, Settings::expiry_days() );
		$this->assertSame( 6, Settings::retention_months() );

		remove_all_filters( 'perfquote_default_expiry_days' );
		remove_all_filters( 'perfquote_retention_months' );
		add_filter( 'perfquote_default_expiry_days', fn() => 0 );
		add_filter( 'perfquote_retention_months', fn() => 0 );
		$this->assertSame( 1, Settings::expiry_days() );
		$this->assertSame( 1, Settings::retention_months() );
	}

	public function test_option_is_stored_with_autoload_on() {
		Settings::save(
			array(
				'expiry_days'   => 20,
				'reminder_days' => 0,
			)
		);

		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery -- reads the autoload column itself.
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM $wpdb->options WHERE option_name = %s", Settings::KEY ) );
		// WordPress 6.6+ writes 'on' (or 'auto-on', 'auto'); older versions wrote 'yes'.
		$this->assertContains( $autoload, array( 'yes', 'on', 'auto-on', 'auto' ) );
		$this->assertTrue( Settings::AUTOLOAD );
	}

	public function test_quote_page_url_is_empty_unless_a_published_page_is_chosen() {
		$this->assertSame( '', Settings::quote_page_url() );

		$draft = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);
		Settings::save( array( 'quote_page' => $draft ) );
		$this->assertSame( '', Settings::quote_page_url() );

		$gone = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		Settings::save( array( 'quote_page' => $gone ) );
		wp_delete_post( $gone, true );
		Settings::flush();
		$this->assertSame( '', Settings::quote_page_url() );

		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		Settings::save( array( 'quote_page' => $page ) );
		$this->assertSame( get_permalink( $page ), Settings::quote_page_url() );
	}
}
