<?php
/**
 * The personal-data exporter, eraser and suggested privacy-policy text (SPEC §9, F7, §13).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Privacy;

use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\Status;
use Performant\RequestAQuote\Quote\TokenService;
use Performant\RequestAQuote\Settings;

/**
 * Adds our quotes to WordPress's privacy tools (Tools → Export / Erase Personal Data). No CORE library is vendored
 * here, so CORE C13 is written with WordPress's own APIs. Orders are left to WooCommerce's own exporter and eraser.
 */
class Handlers {

	const ID       = 'performant-request-a-quote';
	const GROUP_ID = 'perfquote-quotes';
	const PAGE     = 50;

	/**
	 * Quote store.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Builds the handlers.
	 *
	 * @param Repository $repository Quote store.
	 */
	public function __construct( Repository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Hook the exporter, the eraser and the policy text.
	 */
	public static function register(): void {
		$handlers = new self( new Repository() );
		add_filter( 'wp_privacy_personal_data_exporters', array( $handlers, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $handlers, 'add_eraser' ) );
		add_action( 'admin_init', array( self::class, 'add_policy_text' ) );
	}

	/**
	 * Add our exporter.
	 *
	 * @param mixed $exporters Exporters (another plugin's filter may have broken the array).
	 * @return array<string,mixed>
	 */
	public function add_exporter( $exporters ): array {
		$exporters             = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Quote requests', 'performant-request-a-quote' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add our eraser.
	 *
	 * @param mixed $erasers Erasers (another plugin's filter may have broken the array).
	 * @return array<string,mixed>
	 */
	public function add_eraser( $erasers ): array {
		$erasers             = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Quote requests', 'performant-request-a-quote' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * One page of an email's quotes, by id ascending.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int,array<string,mixed>>, done: bool}
	 */
	public function export( $email, $page = 1 ): array {
		$page = max( 1, (int) $page );
		$ids  = $this->repository->ids_by_email( (string) $email, self::PAGE, ( $page - 1 ) * self::PAGE );
		$data = array();
		foreach ( $ids as $id ) {
			$quote = $this->repository->get( $id );
			if ( null !== $quote ) {
				$data[] = $this->export_item( $quote );
			}
		}
		return array(
			'data' => $data,
			'done' => count( $ids ) < self::PAGE,
		);
	}

	/**
	 * Anonymise one page of an email's quotes. Erased rows no longer match, so every page reads from offset 0.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1 (unused: see above).
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public function erase( $email, $page = 1 ): array {
		unset( $page );
		$ids     = $this->repository->ids_by_email( (string) $email, self::PAGE, 0 );
		$tokens  = new TokenService( $this->repository );
		$removed = false;
		foreach ( $ids as $id ) {
			$changed = $this->repository->update(
				$id,
				array(
					'name'  => wp_privacy_anonymize_data( 'text' ),
					'email' => wp_privacy_anonymize_data( 'email' ),
					'note'  => null,
				)
			);
			$revoked = $tokens->revoke( $id );
			$removed = $removed || $changed || $revoked;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $ids ) < self::PAGE,
		);
	}

	/**
	 * Register the suggested privacy-policy text (Settings → Privacy → Policy guide).
	 */
	public static function add_policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'Performant Request a Quote', wp_kses_post( wpautop( self::policy_text(), false ) ) );
	}

	/**
	 * The suggested text, as the shopper reads it.
	 */
	public static function policy_text(): string {
		$months = Settings::retention_months();
		return implode(
			"\n\n",
			array(
				__( 'When you ask us for a quote, we store your name, your email address, your note and the products and quantities you asked about, so that we can answer your request.', 'performant-request-a-quote' ),
				sprintf(
					/* translators: %d: number of months. */
					_n( 'We keep a quote request for %d month after its last change, then delete it.', 'We keep a quote request for %d months after its last change, then delete it.', $months, 'performant-request-a-quote' ),
					$months
				),
				__( 'To stop abuse of the request form, we keep a salted hash of your IP address for one hour. The form sets no cookie.', 'performant-request-a-quote' ),
				__( 'Your request is not sent to anyone else: we email only the store and you.', 'performant-request-a-quote' ),
			)
		);
	}

	/**
	 * The export item for one quote.
	 *
	 * @param array<string,mixed> $quote Quote row.
	 * @return array<string,mixed>
	 */
	private function export_item( array $quote ): array {
		$created = (int) strtotime( $quote['created_gmt'] . ' UTC' );
		$fields  = array(
			__( 'Quote number', 'performant-request-a-quote' ) => (string) $quote['id'],
			__( 'Date', 'performant-request-a-quote' )   => (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $created ),
			__( 'Name', 'performant-request-a-quote' )   => (string) $quote['name'],
			__( 'Email', 'performant-request-a-quote' )  => (string) $quote['email'],
			__( 'Note', 'performant-request-a-quote' )   => (string) $quote['note'],
			__( 'Lines', 'performant-request-a-quote' )  => $this->lines_text( (int) $quote['id'] ),
			__( 'Status', 'performant-request-a-quote' ) => Status::label( (string) $quote['status'] ),
		);
		$data    = array();
		foreach ( $fields as $name => $value ) {
			$data[] = array(
				'name'  => $name,
				'value' => $value,
			);
		}
		return array(
			'group_id'    => self::GROUP_ID,
			'group_label' => __( 'Quote requests', 'performant-request-a-quote' ),
			'item_id'     => 'perfquote-quote-' . (int) $quote['id'],
			'data'        => $data,
		);
	}

	/**
	 * A quote's lines as "name × quantity", joined by ", ".
	 *
	 * @param int $quote_id Quote id.
	 */
	private function lines_text( int $quote_id ): string {
		$lines = array();
		foreach ( $this->repository->lines( $quote_id ) as $line ) {
			$lines[] = $line['name'] . ' × ' . (int) $line['quantity'];
		}
		return implode( ', ', $lines );
	}
}
