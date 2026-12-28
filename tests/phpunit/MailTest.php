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
use Performant\RequestAQuote\Mail\ReminderEmail;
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
			array_map( 'unlink', (array) glob( $this->theme_dir . '/woocommerce/emails/*.php' ) );
			@rmdir( $this->theme_dir . '/woocommerce/emails' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@rmdir( $this->theme_dir . '/woocommerce' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@rmdir( $this->theme_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		reset_phpmailer_instance();
		Settings::flush();
		parent::tear_down();
	}

	private function quote( string $email = 'ada@example.com' ): int {
		$id = ( new Repository() )->create(
			array(
				'name'            => 'Ada Lovelace',
				'email'           => $email,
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

	public function test_a_plus_tagged_mixed_case_address_is_the_exact_recipient_and_reply_to() {
		Settings::save( array( 'shop_email' => 'store@example.com' ) );
		$address = 'Ann.Lee+Quotes@Example.com';
		$id      = $this->quote( $address );

		do_action( 'perfquote_quote_sent', $id, self::ACCEPT );
		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertSame( array( array( $address, '' ) ), $sent[0]['to'] );

		reset_phpmailer_instance();
		do_action( 'perfquote_request_created', $id );
		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertSame( array( array( 'store@example.com', '' ) ), $sent[0]['to'] );
		$this->assertStringContainsString( '<' . $address . '>', $sent[0]['header'] );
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
		$this->use_theme_template( 'perfquote-quote-ready.php', '<?php echo "THEME OVERRIDE ", esc_html( $accept_url );' );
		$id = $this->quote();

		do_action( 'perfquote_quote_sent', $id, self::ACCEPT );

		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'THEME OVERRIDE', $sent[0]['body'] );
		$this->assertStringNotContainsString( 'View and accept your quote', $sent[0]['body'] );
	}

	/**
	 * A theme with one WooCommerce email template.
	 *
	 * @param string $file     File name under woocommerce/emails/.
	 * @param string $contents Its PHP.
	 */
	private function use_theme_template( string $file, string $contents ): void {
		$this->theme_dir = get_temp_dir() . 'perfquote-theme-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->theme_dir . '/woocommerce/emails' );
		file_put_contents( $this->theme_dir . '/woocommerce/emails/' . $file, $contents );
		$dir = $this->theme_dir;
		add_filter(
			'stylesheet_directory',
			static function () use ( $dir ) {
				return $dir;
			}
		);
		wp_cache_flush();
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
		$this->assertInstanceOf( ReminderEmail::class, $admin['perfquote_reminder'] );
		$this->assertTrue( $admin['perfquote_reminder']->is_customer_email() );
		$this->assertArrayNotHasKey( 'perfquote_reminder', $front );
	}

	/**
	 * A reminder email as it is built for a send, with WooCommerce's mailer loaded.
	 */
	private function reminder(): ReminderEmail {
		WC()->mailer();
		return new ReminderEmail();
	}

	public function test_a_reminder_goes_to_the_shopper_only_without_a_token_or_any_link() {
		Settings::save( array( 'shop_email' => 'store@example.com' ) );
		// The default footer links to WooCommerce; this checks our own content has no link.
		update_option( 'woocommerce_email_footer_text', '{site_title}' );
		$id    = $this->quote();
		$email = $this->reminder();

		$this->assertTrue( $email->trigger( $id ) );

		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertSame( array( array( 'ada@example.com', '' ) ), $sent[0]['to'] );
		$this->assertSame( array(), $sent[0]['cc'] );
		$this->assertSame( array(), $sent[0]['bcc'] );
		$this->assertStringNotContainsStringIgnoringCase( 'Cc:', $sent[0]['header'] );
		$this->assertStringNotContainsStringIgnoringCase( 'Bcc:', $sent[0]['header'] );
		$expected_date = wp_date( get_option( 'date_format' ), strtotime( '2027-01-31 12:00:00 UTC' ) );
		$this->assertSame( 'Your quote #' . $id . ' expires on ' . $expected_date, $sent[0]['subject'] );
		$bodies = array( $sent[0]['body'], $email->get_content_html(), $email->get_content_plain() );
		foreach ( $bodies as $body ) {
			$this->assertStringContainsString( 'expires on ' . $expected_date, $body );
			$this->assertStringContainsString( '#' . $id, $body );
			$this->assertStringContainsString( 'use the link in the quote email we sent you', $body );
			$this->assertStringNotContainsString( 'perfquote=', $body );
			$this->assertStringNotContainsString( 'href', $body );
			$this->assertStringNotContainsString( '://', $body );
			$this->assertStringNotContainsString( hash( 'sha256', 'not-in-any-email' ), $body );
			$this->assertDoesNotMatchRegularExpression( '/(?<![A-Za-z0-9_-])[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/', $body );
		}
	}

	public function test_a_reminder_for_an_accepted_quote_links_to_the_order_pay_page() {
		$pay   = 'https://example.org/checkout/order-pay/12/?pay_for_order=true&lang=en';
		$id    = $this->quote();
		$email = $this->reminder();

		$this->assertTrue( $email->trigger( $id, $pay ) );

		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertSame( array( array( 'ada@example.com', '' ) ), $sent[0]['to'] );
		foreach ( array( $sent[0]['body'], $email->get_content_html() ) as $body ) {
			// The CSS inliner may write the ampersand as &amp; rather than esc_url()'s &#038;.
			$this->assertMatchesRegularExpression( '#href="https://example\.org/checkout/order-pay/12/\?pay_for_order=true&(amp|\#038);lang=en"#', $body );
			$this->assertStringContainsString( 'Pay for your order', $body );
			$this->assertStringContainsString( 'waiting for payment', $body );
			$this->assertStringNotContainsString( 'perfquote=', $body );
		}
		$plain = $email->get_content_plain();
		$this->assertStringContainsString( $pay, $plain );
		$this->assertStringNotContainsString( 'perfquote=', $plain );
		$this->assertStringNotContainsString( 'use the link in the quote email', $plain );
	}

	public function test_a_theme_template_replaces_the_reminder() {
		$this->use_theme_template( 'perfquote-reminder.php', '<?php echo "THEME REMINDER ", esc_html( $expires );' );
		$id = $this->quote();

		$this->assertTrue( $this->reminder()->trigger( $id ) );

		$sent = $this->sent();
		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'THEME REMINDER', $sent[0]['body'] );
		$this->assertStringNotContainsString( 'use the link in the quote email', $sent[0]['body'] );
	}

	public function test_a_disabled_reminder_sends_nothing() {
		update_option( 'woocommerce_perfquote_reminder_settings', array( 'enabled' => 'no' ) );
		$id = $this->quote();

		$this->assertFalse( $this->reminder()->trigger( $id ) );

		$this->assertCount( 0, $this->sent() );
	}

	public function test_a_missing_quote_or_bad_address_sends_no_reminder() {
		$id = $this->quote();
		( new Repository() )->update( $id, array( 'email' => 'not-an-email' ) );
		$email = $this->reminder();

		$this->assertFalse( $email->trigger( $id ) );
		$this->assertFalse( $email->trigger( $id + 1000 ) );

		$this->assertCount( 0, $this->sent() );
	}

	public function test_a_failed_reminder_is_recorded_until_a_later_reminder_works() {
		$repository = new Repository();
		$id         = $this->quote();
		add_filter( 'pre_wp_mail', '__return_false' );

		$this->assertFalse( $this->reminder()->trigger( $id ) );

		$this->assertStringStartsWith( 'Reminder not sent: ', (string) $repository->get( $id )['last_error'] );
		$this->assertEmpty( $repository->get( $id )['reminded'] );

		remove_filter( 'pre_wp_mail', '__return_false' );
		$this->assertTrue( $this->reminder()->trigger( $id ) );

		$this->assertEmpty( $repository->get( $id )['last_error'] );
	}

	public function test_a_working_reminder_leaves_an_email_not_sent_error() {
		$repository = new Repository();
		$id         = $this->quote();
		$repository->update( $id, array( 'last_error' => 'Email not sent: SMTP connect() failed.' ) );

		$this->assertTrue( $this->reminder()->trigger( $id ) );

		$this->assertSame( 'Email not sent: SMTP connect() failed.', $repository->get( $id )['last_error'] );
	}
}
