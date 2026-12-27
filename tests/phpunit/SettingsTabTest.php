<?php
/**
 * Admin\SettingsTab: the F9 fields, their save, the quote page and the §11 notice.
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Admin\SettingsTab;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Settings;
use WP_UnitTestCase;

/**
 * Covers SPEC §9 Admin\SettingsTab, F9 and §14's page creation.
 */
class SettingsTabTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		delete_option( Settings::KEY );
		Settings::flush();
		$user = new \WP_User( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$user->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user->ID );
	}

	public function tear_down() {
		delete_option( Settings::KEY );
		Settings::flush();
		parent::tear_down();
	}

	private function render(): string {
		ob_start();
		SettingsTab::render();
		return (string) ob_get_clean();
	}

	/**
	 * A full valid form, with changes.
	 *
	 * @param array<string,string> $changes Values to change.
	 * @return array<string,string>
	 */
	private function form( array $changes = array() ): array {
		return $changes + array(
			'button'           => 'quote_only',
			'quote_page'       => '0',
			'expiry_days'      => '14',
			'retention_months' => '24',
			'shop_email'       => '',
		);
	}

	private function quote_pages(): array {
		return get_posts(
			array(
				'post_type'   => 'page',
				'post_status' => 'any',
				'title'       => 'Request a quote',
				'fields'      => 'ids',
			)
		);
	}

	/**
	 * Run process() and store its notice the way handle() does.
	 *
	 * @param array<string,mixed> $post Form.
	 */
	private function save( array $post ): array {
		$result = SettingsTab::process( $post );
		set_transient( 'perfquote_settings_notice_' . get_current_user_id(), $result, MINUTE_IN_SECONDS );
		Settings::flush();
		return $result;
	}

	public function test_renders_the_six_fields_with_defaults() {
		$html = $this->render();

		$this->assertMatchesRegularExpression( '/name="button" value="quote_only" checked=/', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="button" value="all" checked=/', $html );
		$this->assertStringContainsString( 'name="quote_page"', $html, 'The chooser shows even on a site with no pages.' );
		$this->assertStringContainsString( '— Choose —', $html );
		$this->assertStringContainsString( 'Create the quote page', $html );
		$this->assertStringContainsString( 'name="expiry_days" value="14"', $html );
		$this->assertStringContainsString( 'name="retention_months" value="24"', $html );
		$this->assertStringContainsString( 'name="reminder_days" value="3" min="0" max="30"', $html );
		$this->assertStringContainsString( 'Reminder days before expiry', $html );
		$this->assertStringContainsString( 'name="shop_email" value="" placeholder="' . get_option( 'admin_email' ) . '"', $html );
		$this->assertMatchesRegularExpression( '/name="keep_data" value="1" \/>/', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( 'value="perfquote_settings"', $html );
	}

	public function test_a_valid_post_stores_the_values() {
		$result = $this->save(
			$this->form(
				array(
					'expiry_days'      => '30',
					'retention_months' => '6',
					'shop_email'       => 'quotes@example.com',
					'keep_data'        => '1',
				)
			)
		);

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'Settings saved.', $result['message'] );
		$this->assertSame( 30, Settings::get( 'expiry_days' ) );
		$this->assertSame( 6, Settings::get( 'retention_months' ) );
		$this->assertSame( 'quotes@example.com', Settings::get( 'shop_email' ) );
		$this->assertTrue( Settings::get( 'keep_data' ) );
		$this->assertStringContainsString( 'Settings saved.', $this->render() );

		$this->save( $this->form() );
		$this->assertFalse( Settings::get( 'keep_data' ), 'An unticked box clears it.' );
	}

	public function test_an_invalid_expiry_names_the_field_and_stores_nothing() {
		$result = $this->save(
			$this->form(
				array(
					'expiry_days'      => '0',
					'retention_months' => '7',
				)
			)
		);

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'Quotes are valid for', $result['message'] );
		$this->assertFalse( get_option( Settings::KEY ) );
		$this->assertSame( 24, Settings::get( 'retention_months' ) );

		$html = $this->render();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'Quotes are valid for', $html );
		$this->assertStringContainsString( 'name="expiry_days" value="0"', $html, 'The posted values show again.' );
		$this->assertStringContainsString( 'name="retention_months" value="7"', $html );
	}

	public function test_reminder_days_31_names_the_field_and_stores_nothing_and_zero_saves() {
		$result = $this->save( $this->form( array( 'reminder_days' => '31' ) ) );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'Reminder days before expiry', $result['message'] );
		$this->assertFalse( get_option( Settings::KEY ) );

		$result = $this->save( $this->form( array( 'reminder_days' => '0' ) ) );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 0, Settings::reminder_days() );
	}

	public function test_switching_to_all_with_no_page_creates_one() {
		$result = $this->save( $this->form( array( 'button' => 'all' ) ) );

		$pages = $this->quote_pages();
		$this->assertCount( 1, $pages );
		$this->assertSame( (int) $pages[0], Settings::get( 'quote_page' ) );
		$this->assertSame( 'all', Settings::get( 'button' ) );
		$this->assertStringContainsString( 'Created the Request a quote page.', $result['message'] );
		$this->assertStringContainsString( get_permalink( $pages[0] ), $this->render() );
	}

	public function test_create_the_quote_page_twice_creates_one() {
		$this->save( $this->form( array( 'create_page' => '1' ) ) );
		$id = Settings::get( 'quote_page' );
		$this->save(
			$this->form(
				array(
					'create_page' => '1',
					'quote_page'  => (string) $id,
				)
			)
		);

		$this->assertCount( 1, $this->quote_pages() );
		$this->assertSame( $id, Settings::get( 'quote_page' ) );
		$this->assertStringNotContainsString( 'Create the quote page', $this->render() );
	}

	public function test_unsupported_notice_only_with_subscriptions() {
		$notice = 'Subscription and composite products can&#039;t be quoted yet';
		if ( ! class_exists( 'WC_Subscriptions' ) && ! class_exists( 'WC_Composite_Products' ) ) {
			$this->assertStringNotContainsString( $notice, $this->render() );
			class_alias( \stdClass::class, 'WC_Subscriptions' );
		}
		$this->assertStringContainsString( $notice, $this->render() );
	}

	public function test_prints_the_labelled_read_only_diagnostics_and_the_button() {
		$html = $this->render();
		$this->assertStringContainsString( 'Copy diagnostics', $html );
		$this->assertMatchesRegularExpression( '/<label[^>]*for="perfquote-diagnostics-text"/', $html );
		$this->assertMatchesRegularExpression( '/<textarea[^>]*id="perfquote-diagnostics-text"[^>]*readonly/', $html );
		$this->assertStringContainsString( 'id="perfquote-diagnostics-copy"', $html );
	}
}
