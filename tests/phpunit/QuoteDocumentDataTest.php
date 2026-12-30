<?php
/**
 * Accept\QuoteDocument: the perfquote_quote_document_data filter and the "Your quote" attachment (SPEC §8 F10, §12).
 *
 * Kept apart from QuoteDocumentTest (the print view) so each file stays under ~300 lines.
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Tests;

use Performant\RequestAQuote\Accept\AcceptPage;
use Performant\RequestAQuote\Accept\QuoteDocument;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\TokenService;
use Performant\RequestAQuote\Settings;
use Performant\RequestAQuote\Tests\Fixtures\StoreFixture;
use WP_UnitTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Temp files; WordPress's and WooCommerce's own hooks.

/**
 * Covers F10's filter and email attachment pass-through.
 */
class QuoteDocumentDataTest extends WP_UnitTestCase {

	/**
	 * Attachments of each wp_mail() call, in order.
	 *
	 * @var array<int,array<int,string>>
	 */
	private $attachments = array();

	/**
	 * URLs requested over HTTP.
	 *
	 * @var string[]
	 */
	private $requests = array();

	/**
	 * Temp file made for a test.
	 *
	 * @var string
	 */
	private $file = '';

	/**
	 * The stand-in PDF plugin's woocommerce_email_attachments callback, removed in tear_down.
	 *
	 * @var callable|null
	 */
	private $stand_in = null;

	public function set_up() {
		parent::set_up();
		StoreFixture::require_woocommerce( $this );
		Lifecycle::install();
		Settings::flush();
		reset_phpmailer_instance();
		add_filter( 'pre_wp_mail', array( $this, 'capture' ), 1, 2 );
		add_filter( 'pre_http_request', array( $this, 'no_http' ), 10, 3 );
	}

	public function tear_down() {
		remove_all_filters( 'perfquote_quote_document_data' );
		remove_filter( 'pre_wp_mail', array( $this, 'capture' ), 1 );
		remove_filter( 'pre_http_request', array( $this, 'no_http' ), 10 );
		if ( null !== $this->stand_in ) {
			remove_filter( 'woocommerce_email_attachments', $this->stand_in, 10 );
			$this->stand_in = null;
		}
		if ( '' !== $this->file && file_exists( $this->file ) ) {
			unlink( $this->file );
		}
		reset_phpmailer_instance();
		Settings::flush();
		parent::tear_down();
	}

	/**
	 * Records each email's attachments, then lets the mock mailer send it.
	 *
	 * @param null|bool           $short_circuit Earlier result.
	 * @param array<string,mixed> $atts          wp_mail() arguments.
	 * @return null|bool
	 */
	public function capture( $short_circuit, $atts ) {
		$this->attachments[] = array_values( (array) $atts['attachments'] );
		return $short_circuit;
	}

	/**
	 * Records and blocks any HTTP request.
	 *
	 * @param mixed  $preempt Earlier result.
	 * @param array  $args    Request arguments.
	 * @param string $url     URL.
	 */
	public function no_http( $preempt, $args, $url ) {
		$this->requests[] = $url;
		return new \WP_Error( 'perfquote_test_no_http', 'Blocked.' );
	}

	/**
	 * A priced, sent quote with a token.
	 *
	 * @return array{0:int,1:string} Quote id and accept URL.
	 */
	private function quote(): array {
		$repo = new Repository();
		$id   = $repo->create(
			array(
				'name'               => 'Ada Lovelace',
				'email'              => 'ada@example.com',
				'store_note'         => 'Thanks for asking',
				'currency'           => 'EUR',
				'prices_include_tax' => 1,
				'expires_gmt'        => '2027-01-31 12:00:00',
				'sent_gmt'           => '2027-01-01 09:00:00',
				'shipping_amount'    => '7.50',
				'status'             => 'sent',
			),
			array(
				array(
					'product_id' => 101,
					'quantity'   => 3,
					'name'       => 'Doc widget',
					'unit_price' => '12.25',
				),
				array(
					'product_id'   => 102,
					'variation_id' => 103,
					'quantity'     => 1,
					'name'         => 'Doc gadget',
					'unit_price'   => '40.00',
				),
			)
		);
		$this->assertIsInt( $id );
		$token = ( new TokenService( $repo ) )->issue( $id );
		$this->assertIsString( $token );
		return array( $id, AcceptPage::url( $token ) );
	}

	/**
	 * A PDF plugin stand-in that returns the given value.
	 *
	 * @param mixed $result What the filter returns.
	 */
	private function returns( $result ): void {
		add_filter(
			'perfquote_quote_document_data',
			static function () use ( $result ) {
				return $result;
			}
		);
	}

	private function temp_file(): string {
		$this->file = wp_tempnam( 'perfquote-doc.pdf' );
		file_put_contents( $this->file, '%PDF-1.4 test' );
		return $this->file;
	}

	public function test_the_filter_gets_the_quote_data_without_the_token() {
		list( $id, $url ) = $this->quote();
		$seen             = array();
		add_filter(
			'perfquote_quote_document_data',
			static function ( $data, $quote_id ) use ( &$seen ) {
				$seen = array( $data, $quote_id );
				return $data;
			},
			10,
			2
		);

		do_action( 'perfquote_quote_sent', $id, $url );

		list( $data, $quote_id ) = $seen;
		$this->assertSame( $id, $quote_id );
		$keys = array( 'id', 'number', 'store_name', 'customer_name', 'customer_email', 'currency', 'prices_include_tax', 'sent_gmt', 'expires_gmt', 'store_note', 'shipping_amount', 'subtotal', 'lines' );
		$this->assertSame( $keys, array_keys( $data ) );
		$this->assertSame( $id, $data['id'] );
		$this->assertSame( (string) $id, $data['number'] );
		$this->assertSame( get_bloginfo( 'name' ), $data['store_name'] );
		$this->assertSame( 'Ada Lovelace', $data['customer_name'] );
		$this->assertSame( 'ada@example.com', $data['customer_email'] );
		$this->assertSame( 'EUR', $data['currency'] );
		$this->assertTrue( $data['prices_include_tax'] );
		$this->assertSame( '2027-01-01 09:00:00', $data['sent_gmt'] );
		$this->assertSame( '2027-01-31 12:00:00', $data['expires_gmt'] );
		$this->assertSame( 'Thanks for asking', $data['store_note'] );
		$this->assertSame( 7.5, $data['shipping_amount'] );
		$this->assertSame( 76.75, $data['subtotal'] );
		$this->assertSame(
			array(
				array(
					'name'         => 'Doc widget',
					'product_id'   => 101,
					'variation_id' => 0,
					'quantity'     => 3,
					'unit_price'   => 12.25,
					'total'        => 36.75,
				),
				array(
					'name'         => 'Doc gadget',
					'product_id'   => 102,
					'variation_id' => 103,
					'quantity'     => 1,
					'unit_price'   => 40.0,
					'total'        => 40.0,
				),
			),
			$data['lines']
		);

		$token = (string) wp_parse_args( (string) wp_parse_url( $url, PHP_URL_QUERY ) )[ AcceptPage::QUERY ];
		$hash  = (string) ( new Repository() )->get( $id )['token_hash'];
		array_walk_recursive(
			$data,
			function ( $value ) use ( $token, $hash ) {
				$value = (string) $value;
				$this->assertNotSame( $token, $value );
				$this->assertNotSame( $hash, $value );
				$this->assertStringNotContainsString( 'perfquote=', $value );
			}
		);
	}

	public function test_a_returned_file_is_attached_to_the_your_quote_email_only_and_then_unhooked() {
		Settings::save( array( 'shop_email' => 'store@example.com' ) );
		list( $id, $url ) = $this->quote();
		$file             = $this->temp_file();
		$this->returns( $file );

		do_action( 'perfquote_quote_sent', $id, $url );
		$this->assertFalse( has_filter( 'woocommerce_email_attachments', array( QuoteDocument::class, 'attach' ) ) );
		do_action( 'perfquote_request_created', $id );
		$order = wc_create_order();
		$order->set_billing_email( 'ada@example.com' );
		$order->save();
		WC()->mailer()->emails['WC_Email_Customer_Note']->trigger(
			array(
				'order_id'      => $order->get_id(),
				'customer_note' => 'A note',
			)
		);

		$this->assertSame( array( array( $file ), array(), array() ), $this->attachments );
		$this->assertTrue( file_exists( $file ), 'The PDF plugin owns its file: we leave it.' );
		$this->assertSame( array(), $this->requests );
	}

	public function test_attach_adds_the_file_to_our_email_id_only() {
		list( $id ) = $this->quote();
		$file       = $this->temp_file();
		$this->returns( $file );

		$this->assertSame( $file, QuoteDocument::file_for( $id ) );
		$this->assertSame( array( 'a.txt' ), QuoteDocument::attach( array( 'a.txt' ), 'customer_note' ) );
		$this->assertSame( array( 'a.txt' ), QuoteDocument::attach( array( 'a.txt' ), 'perfquote_new_request' ) );
		$this->assertSame( array( 'a.txt', $file ), QuoteDocument::attach( array( 'a.txt' ), 'perfquote_quote_ready' ) );
	}

	public function test_the_attachment_is_unhooked_when_the_send_fails() {
		list( $id, $url ) = $this->quote();
		$this->returns( $this->temp_file() );
		add_filter( 'pre_wp_mail', '__return_false' );

		do_action( 'perfquote_quote_sent', $id, $url );

		remove_filter( 'pre_wp_mail', '__return_false' );
		$this->assertCount( 1, $this->attachments );
		$this->assertFalse( has_filter( 'woocommerce_email_attachments', array( QuoteDocument::class, 'attach' ) ) );
	}

	/**
	 * Returns a PDF plugin might give that we must ignore.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public function ignored_returns(): array {
		return array(
			'missing file' => array( '/tmp/perfquote-no-such-file.pdf' ),
			'directory'    => array( 'DIR' ),
			'URL'          => array( 'https://example.com/quote.pdf' ),
			'stream'       => array( 'php://memory' ),
			'empty'        => array( '' ),
			'non-string'   => array( 42 ),
			'null'         => array( null ),
		);
	}

	/**
	 * Each ignored return sends the email as it would be without a PDF plugin.
	 *
	 * @dataProvider ignored_returns
	 *
	 * @param mixed $result What the filter returns.
	 */
	public function test_a_bad_return_sends_the_email_without_an_attachment( $result ) {
		list( $id, $url ) = $this->quote();
		$this->returns( 'DIR' === $result ? get_temp_dir() : $result );

		do_action( 'perfquote_quote_sent', $id, $url );

		$this->assertSame( array( array() ), $this->attachments );
		$this->assertSame( '', ( new Repository() )->get( $id )['last_error'] ?? '' );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * SPEC §15.8: a PDF plugin that knows nothing of our filter gets "Your quote" through WooCommerce's attachments filter.
	 */
	public function test_a_third_party_attachments_callback_sees_your_quote_and_its_file_is_attached() {
		list( $id, $url ) = $this->quote();
		$file             = $this->temp_file();
		$seen             = array();
		$this->assertFalse( has_filter( 'perfquote_quote_document_data' ), 'No PDF plugin listens to our filter.' );
		$this->stand_in = static function ( $attachments, $email_id, $email_object = null ) use ( $file, &$seen ) {
			$seen[]        = array( $email_id, is_object( $email_object ) ? get_class( $email_object ) : null );
			$attachments[] = $file;
			return $attachments;
		};
		add_filter( 'woocommerce_email_attachments', $this->stand_in, 10, 4 );

		do_action( 'perfquote_quote_sent', $id, $url );

		// WooCommerce passes null as the email object for this email; a stand-in that decides by that object gets nothing.
		$this->assertSame( array( array( 'perfquote_quote_ready', null ) ), $seen );
		$sent = tests_retrieve_phpmailer_instance()->getAttachments();
		$this->assertCount( 1, $sent );
		$this->assertSame( $file, $sent[0][0] );
		$this->assertSame( array( array( $file ) ), $this->attachments );
	}

	/**
	 * A stand-in that attaches its file to every email but ours adds nothing to "Your quote".
	 */
	public function test_a_third_party_callback_that_attaches_for_another_email_adds_nothing_to_your_quote() {
		list( $id, $url ) = $this->quote();
		$file             = $this->temp_file();
		$this->stand_in   = static function ( $attachments, $email_id ) use ( $file ) {
			if ( 'perfquote_quote_ready' !== $email_id ) {
				$attachments[] = $file;
			}
			return $attachments;
		};
		add_filter( 'woocommerce_email_attachments', $this->stand_in, 10, 4 );

		do_action( 'perfquote_quote_sent', $id, $url );

		$this->assertSame( array( array() ), $this->attachments );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->getAttachments() );
	}

	public function test_with_no_callback_the_email_is_unchanged_and_no_data_is_built() {
		list( $id, $url ) = $this->quote();

		$this->assertSame( '', QuoteDocument::file_for( $id ) );
		do_action( 'perfquote_quote_sent', $id, $url );

		$this->assertSame( array( array() ), $this->attachments );
		$this->assertFalse( has_filter( 'woocommerce_email_attachments', array( QuoteDocument::class, 'attach' ) ) );
	}
}
