<?php
/**
 * The Quotes list: WordPress's native list table (SPEC §9 Admin UI, F3).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Admin;

use Performant\RequestAQuote\Mail\QuoteEmails;
use Performant\RequestAQuote\Quote\Repository;
use Performant\RequestAQuote\Quote\Status;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Number, date, name, email, total, status and expiry; status views, search, 20 per page, newest first.
 * Four queries per page whatever the store's size: the page, its count, the status counts and the totals.
 */
class QuotesListTable extends \WP_List_Table {

	const PER_PAGE = 20;

	/**
	 * Where quotes are read.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Quotes per status.
	 *
	 * @var array<string,int>
	 */
	private $counts = array();

	/**
	 * Totals of the quotes on this page, by id.
	 *
	 * @var array<int,string|null>
	 */
	private $totals = array();

	/**
	 * Builds the table.
	 *
	 * @param Repository $repository Where quotes are read.
	 */
	public function __construct( Repository $repository ) {
		parent::__construct(
			array(
				'singular' => 'quote',
				'plural'   => 'quotes',
				'ajax'     => false,
				'screen'   => 'woocommerce_page_' . QuotesScreen::SLUG,
			)
		);
		$this->repository = $repository;
	}

	/**
	 * Read this page's quotes, the status counts and the totals.
	 */
	public function prepare_items(): void {
		$this->counts          = $this->repository->counts_by_status();
		$result                = $this->repository->list(
			array(
				'status'   => $this->current_status(),
				'search'   => $this->current_search(),
				'page'     => $this->get_pagenum(),
				'per_page' => self::PER_PAGE,
			)
		);
		$this->items           = $result['rows'];
		$this->totals          = $this->repository->totals( array_column( $this->items, 'id' ) );
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'number' );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Whether the store has no quotes at all (not just none for this filter).
	 */
	public function is_store_empty(): bool {
		return 0 === array_sum( $this->counts );
	}

	/**
	 * Column headings.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'number'  => __( 'Number', 'performant-request-a-quote' ),
			'date'    => __( 'Date', 'performant-request-a-quote' ),
			'name'    => __( 'Name', 'performant-request-a-quote' ),
			'email'   => __( 'Email', 'performant-request-a-quote' ),
			'total'   => __( 'Total', 'performant-request-a-quote' ),
			'status'  => __( 'Status', 'performant-request-a-quote' ),
			'expires' => __( 'Expires', 'performant-request-a-quote' ),
		);
	}

	/**
	 * All, then each status that has quotes, with counts.
	 *
	 * @return array<string,string>
	 */
	protected function get_views() {
		$current = $this->current_status();
		$views   = array(
			'all' => $this->view_link( '', __( 'All', 'performant-request-a-quote' ), array_sum( $this->counts ), '' === $current ),
		);
		foreach ( $this->counts as $status => $count ) {
			if ( $count > 0 ) {
				$views[ $status ] = $this->view_link( $status, Status::label( $status ), $count, $status === $current );
			}
		}
		return $views;
	}

	/**
	 * One view link.
	 *
	 * @param string $status  Status or '' for All.
	 * @param string $label   Label.
	 * @param int    $count   Quotes in the view.
	 * @param bool   $current Whether it's the current view.
	 */
	private function view_link( string $status, string $label, int $count, bool $current ): string {
		return sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
			esc_url( QuotesScreen::url( '' === $status ? array() : array( 'status' => $status ) ) ),
			$current ? ' class="current" aria-current="page"' : '',
			esc_html( $label ),
			esc_html( number_format_i18n( $count ) )
		);
	}

	/**
	 * Number, linking to the editor.
	 *
	 * @param array<string,mixed> $item Quote.
	 */
	protected function column_number( $item ): string {
		return sprintf( '<a href="%1$s"><strong>#%2$d</strong></a>', esc_url( QuotesScreen::url( array( 'quote' => (int) $item['id'] ) ) ), (int) $item['id'] );
	}

	/**
	 * Created, in the store's time zone.
	 *
	 * @param array<string,mixed> $item Quote.
	 */
	protected function column_date( $item ): string {
		return esc_html( $this->store_date( (string) $item['created_gmt'] ) );
	}

	/**
	 * Total in the quote's currency, or a dash when unpriced.
	 *
	 * @param array<string,mixed> $item Quote.
	 */
	protected function column_total( $item ): string {
		$total = $this->totals[ (int) $item['id'] ] ?? null;
		if ( null === $total || ! function_exists( 'wc_price' ) ) {
			return '—';
		}
		return wp_kses_post( wc_price( (float) $total, array( 'currency' => (string) $item['currency'] ) ) );
	}

	/**
	 * The status word; "Email not sent" or "Reminder not sent" below it when the last email failed (F2, F9, F11).
	 *
	 * @param array<string,mixed> $item Quote.
	 */
	protected function column_status( $item ): string {
		$html  = esc_html( Status::label( (string) $item['status'] ) );
		$error = (string) ( $item['last_error'] ?? '' );
		if ( 0 === strpos( $error, QuoteEmails::ERROR_PREFIX ) ) {
			$html .= sprintf( '<br /><span class="perfquote-error" title="%1$s">%2$s</span>', esc_attr( $error ), esc_html__( 'Email not sent', 'performant-request-a-quote' ) );
		} elseif ( 0 === strpos( $error, QuoteEmails::REMINDER_ERROR_PREFIX ) ) {
			$html .= sprintf( '<br /><span class="perfquote-error" title="%1$s">%2$s</span>', esc_attr( $error ), esc_html__( 'Reminder not sent', 'performant-request-a-quote' ) );
		}
		return $html;
	}

	/**
	 * Expiry date, or a dash.
	 *
	 * @param array<string,mixed> $item Quote.
	 */
	protected function column_expires( $item ): string {
		$expires = (string) ( $item['expires_gmt'] ?? '' );
		return '' === $expires ? '—' : esc_html( $this->store_date( $expires ) );
	}

	/**
	 * Name and email, as text.
	 *
	 * @param array<string,mixed> $item        Quote.
	 * @param string              $column_name Column.
	 */
	protected function column_default( $item, $column_name ): string {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	/**
	 * A GMT datetime as a store date.
	 *
	 * @param string $gmt 'Y-m-d H:i:s' in GMT.
	 */
	private function store_date( string $gmt ): string {
		$time = strtotime( $gmt . ' UTC' );
		return false === $time ? '' : (string) wp_date( (string) get_option( 'date_format' ), $time );
	}

	/**
	 * The status view asked for, if it's a known status.
	 */
	private function current_status(): string {
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		return in_array( $status, Status::ALL, true ) ? $status : '';
	}

	/**
	 * The search asked for.
	 */
	private function current_search(): string {
		return isset( $_REQUEST['s'] ) ? trim( sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search.
	}
}
