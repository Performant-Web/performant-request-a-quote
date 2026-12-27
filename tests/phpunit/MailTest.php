<?php
/**
 * Mail\QuoteEmails: recipients, content, token placement, escaping, failure and theme override (SPEC §9, §12).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Mail\NewRequestEmail;
use Performant\RequestAQuote\Mail\QuoteReadyEmail;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Settings;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WP_Error;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test files for the theme override.

/**
 * Covers F2 and F4's emails and Must never 10.
 */
class MailTest extends WP_UnitTestCase {

	const NOTE   = '<script>alert(1)</script>';
	const ACCEPT = 'https://example.org/quote/?perfquote=abcdefghijABCDEFGHIJ0123456789_-abcdefghijk';

	/**
	 * Theme directory made for the override test.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		Lifecycle::install();
		Settings::flush();
		reset_phpmailer_instance();
	}

	public function tear_down() {
		if ( '' !== $this->theme_dir ) {
			unlink( $this->theme_dir . '/woocommerce/emails/perfquote-quote-ready.php' );
			@rmdir( $this->theme_dir . '/woocommerce/emails' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@rmdir( $this->theme_dir . '/woocommerce' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@rmdir( $this->theme_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		reset_phpmailer_instance();
		Settings::flush();
		parent::tear_down();
	}

	private function quote(): int {
		$id = ( new Repository() )->create(
			array(
				'name'            => 'Ada Lovelace',
				'email'           => 'ada@example.com',
				'note'            => self::NOTE,
				'store_note'      => self::NOTE,
				'currency'        => 'EUR',
				'expires_gmt'     => '2027-01-31 12:00:00',
				'shipping_amount' => '7.50',
				'token_hash'      => hash( 'sha256', 'not-in-any-email' ),
			),
			array(
				array(
					'product_id' => 101,
					'quantity'   => 3,
					'name'       => 'Mail test widget',
					'unit_price' => '12.25',
				),
				array(
					'product_id' => 102,
					'quantity'   => 1,
					'name'       => 'Mail test gadget',
					'unit_price' => '40.00',
				),
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * The emails the mock mailer caught.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function sent(): array {
		return tests_retrieve_phpmailer_instance()->mock_sent;
	}

	public function test_a_new_request_emails_the_store_only_without_a_token() {
		Settings::save( array( 'shop_email' => 'store@example.com' ) );
		$id = $this->quote();

		do_action( 'perfquote_request_created', $id );

		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertSame( array( array( 'store@example.com', '' ) ), $sent[0]['to'] );
		$this->assertStringContainsString( 'New quote request #' . $id, $sent[0]['subject'] );
		$this->assertStringContainsString( 'ada@example.com', $sent[0]['header'] );
		$body = $sent[0]['body'];
		$this->assertStringContainsString( 'Ada Lovelace', $body );
		$this->assertStringContainsString( 'Mail test widget', $body );
		$this->assertStringContainsString( 'Mail test gadget', $body );
		$this->assertStringContainsString( 'page=perfquote&amp;quote=' . $id, $body );
		$this->assertStringNotContainsString( 'perfquote=', $body );
		$this->assertDoesNotMatchRegularExpression( '/(?<![A-Za-z0-9_-])[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/', $body );
		$this->assertStringNotContainsString( hash( 'sha256', 'not-in-any-email' ), $body );
	}

	public function test_a_blank_shop_email_falls_back_to_the_admin_email() {
		$id = $this->quote();

		do_action( 'perfquote_request_created', $id );

		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertSame( get_option( 'admin_email' ), $sent[0]['to'][0][0] );
	}

	public function test_a_sent_quote_emails_the_shopper_only_with_prices_expiry_and_link() {
		Settings::save( array( 'shop_email' => 'store@example.com' ) );
		$id = $this->quote();

		do_action( 'perfquote_quote_sent', $id, self::ACCEPT );

		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertSame( array( array( 'ada@example.com', '' ) ), $sent[0]['to'] );
		$this->assertSame( array(), $sent[0]['cc'] );
		$this->assertSame( array(), $sent[0]['bcc'] );
		$this->assertStringContainsString( 'Your quote from', $sent[0]['subject'] );
		$body = $sent[0]['body'];
		$this->assertStringContainsString( '12.25', $body );
		$this->assertStringContainsString( '36.75', $body );
		$this->assertStringContainsString( '40.00', $body );
		$this->assertStringContainsString( '7.50', $body );
		$this->assertStringContainsString( '&euro;', htmlentities( html_entity_decode( $body ) ) );
		$expected_date = wp_date( get_option( 'date_format' ), strtotime( '2027-01-31 12:00:00 UTC' ) );
		$this->assertStringContainsString( 'This quote is valid until ' . $expected_date . '.', $body );
		$this->assertStringContainsString( 'View and accept your quote', $body );
		$this->assertStringContainsString( esc_url( self::ACCEPT ), $body );
	}

	public function test_a_document_attachment_leaves_the_recipients_unchanged() {
		Settings::save( array( 'shop_email' => 'store@example.com' ) );
		$id   = $this->quote();
		$file = wp_tempnam( 'perfquote-doc.pdf' );
		file_put_contents( $file, '%PDF-1.4 test' );
		$pdf = static function () use ( $file ) {
			return $file;
		};
		add_filter( 'perfquote_quote_document_data', $pdf );

		do_action( 'perfquote_quote_sent', $id, self::ACCEPT );

		remove_filter( 'perfquote_quote_document_data', $pdf );
		unlink( $file );
		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertSame( array( array( 'ada@example.com', '' ) ), $sent[0]['to'] );
		$this->assertSame( array(), $sent[0]['cc'] );
		$this->assertSame( array(), $sent[0]['bcc'] );
		$this->assertSame( array( $file ), array_column( tests_retrieve_phpmailer_instance()->getAttachments(), 0 ) );
	}

	public function test_the_note_is_escaped_in_both_emails() {
		$id = $this->quote();

		do_action( 'perfquote_request_created', $id );
		do_action( 'perfquote_quote_sent', $id, self::ACCEPT );

		$sent = $this->sent();
		$this->assertCount( 2, $sent );
		foreach ( $sent as $mail ) {
			$this->assertStringNotContainsString( '<script>', $mail['body'] );
			$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $mail['body'] );
		}
	}

	public function test_a_failed_send_keeps_the_quote_and_records_the_error_until_a_later_send_works() {
		$repository = new Repository();
		$id         = $this->quote();
		$before     = $repository->get( $id );
		$fail       = static function () {
			do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'SMTP connect() failed.' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook, as wp_mail fires it.
			return false;
		};
		add_filter( 'pre_wp_mail', $fail );

		do_action( 'perfquote_request_created', $id );

		$after = $repository->get( $id );
		$this->assertNotNull( $after );
		$this->assertSame( 'Email not sent: SMTP connect() failed.', $after['last_error'] );
		$ignore = array(
			'last_error'  => '',
			'updated_gmt' => '',
		);
		$this->assertSame( array_diff_key( $before, $ignore ), array_diff_key( $after, $ignore ) );
		$this->assertCount( 2, $repository->lines( $id ) );

		remove_filter( 'pre_wp_mail', $fail );
		do_action( 'perfquote_request_created', $id );

		$this->assertEmpty( $repository->get( $id )['last_error'] );
	}

	public function test_a_false_send_without_an_error_is_recorded_too() {
		$repository = new Repository();
		$id         = $this->quote();
		add_filter( 'pre_wp_mail', '__return_false' );

		do_action( 'perfquote_quote_sent', $id, self::ACCEPT );

		$this->assertStringStartsWith( 'Email not sent: ', (string) $repository->get( $id )['last_error'] );
	}

	public function test_a_theme_template_replaces_ours() {
		$this->theme_dir = get_temp_dir() . 'perfquote-theme-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->theme_dir . '/woocommerce/emails' );
		file_put_contents( $this->theme_dir . '/woocommerce/emails/perfquote-quote-ready.php', '<?php echo "THEME OVERRIDE ", esc_html( $accept_url );' );
		$dir = $this->theme_dir;
		add_filter(
			'stylesheet_directory',
			static function () use ( $dir ) {
				return $dir;
			}
		);
		wp_cache_flush();
		$id = $this->quote();

		do_action( 'perfquote_quote_sent', $id, self::ACCEPT );

		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'THEME OVERRIDE', $sent[0]['body'] );
		$this->assertStringNotContainsString( 'View and accept your quote', $sent[0]['body'] );
	}

	public function test_the_emails_are_built_only_on_the_wc_settings_screen_and_not_on_other_admin_screens() {
		$front = apply_filters( 'woocommerce_email_classes', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		$this->assertArrayNotHasKey( 'perfquote_new_request', $front );

		// The posts list reads each email's settings option on every load (SPEC §10: other admin screens add no query).
		set_current_screen( 'edit-post' );
		$other = apply_filters( 'woocommerce_email_classes', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		$this->assertArrayNotHasKey( 'perfquote_new_request', $other );

		set_current_screen( 'woocommerce_page_wc-settings' );
		$_GET['page'] = 'wc-settings';
		$admin        = apply_filters( 'woocommerce_email_classes', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		unset( $_GET['page'] );
		set_current_screen( 'front' );

		$this->assertInstanceOf( NewRequestEmail::class, $admin['perfquote_new_request'] );
		$this->assertInstanceOf( QuoteReadyEmail::class, $admin['perfquote_quote_ready'] );
		$this->assertTrue( $admin['perfquote_quote_ready']->is_customer_email() );
	}
}
