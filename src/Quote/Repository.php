<?php
/**
 * Quotes and their lines in our two tables (SPEC §9).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Quote;

use Performant\RequestAQuote\Lifecycle;
use WP_Error;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables; callers cache what they show.
// phpcs:disable WordPress.DB.PreparedSQL -- Only our own table names and placeholders are in the SQL; values go through prepare() below.

/**
 * Reads and writes quotes and lines. All SQL is prepared; database errors are returned, never printed or logged.
 * No status rules (Quote\Status), no tokens (Quote\TokenService), no input validation (Request\FormHandler).
 */
class Repository {

	const ROW_CAP     = 20000;
	const PURGE_BATCH = 200;
	const STATUSES    = array( 'new', 'sent', 'accepted', 'paid', 'declined', 'closed', 'expired' );
	const FINISHED    = array( 'paid', 'declined', 'closed', 'expired' );

	/** Columns update() and compare_and_set_status() may write, with their formats. */
	const QUOTE_FIELDS = array(
		'status'             => '%s',
		'name'               => '%s',
		'email'              => '%s',
		'note'               => '%s',
		'sent_gmt'           => '%s',
		'expires_gmt'        => '%s',
		'token_hash'         => '%s',
		'order_id'           => '%d',
		'currency'           => '%s',
		'prices_include_tax' => '%d',
		'shipping_amount'    => '%s',
		'store_note'         => '%s',
		'last_error'         => '%s',
		'reminded'           => '%s',
	);

	/** Columns of a line create() stores, with their formats. */
	const LINE_FIELDS = array(
		'product_id'     => '%d',
		'variation_id'   => '%d',
		'quantity'       => '%d',
		'name'           => '%s',
		'unit_price'     => '%s',
		'stock_snapshot' => '%d',
	);

	/** Columns update_lines() may write. */
	const LINE_UPDATES = array( 'quantity', 'unit_price', 'stock_snapshot' );

	/** Integer columns, cast on read (money stays a string). */
	const INT_COLUMNS = array( 'id', 'quote_id', 'product_id', 'variation_id', 'quantity', 'stock_snapshot', 'order_id', 'prices_include_tax' );

	/**
	 * Most quotes kept; at the cap, finished quotes are purged and then new ones refused.
	 *
	 * @var int
	 */
	private $row_cap;

	/**
	 * Builds a repository.
	 *
	 * @param int $row_cap Most quotes kept (tests use a small one).
	 */
	public function __construct( int $row_cap = self::ROW_CAP ) {
		$this->row_cap = $row_cap;
	}

	/**
	 * Store a new quote and its lines, all or nothing.
	 *
	 * @param array<string,mixed>            $quote Quote columns (status and dates are set here).
	 * @param array<int,array<string,mixed>> $lines Line columns.
	 * @return int|WP_Error The quote id.
	 */
	public function create( array $quote, array $lines ) {
		$room = $this->make_room();
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		$now  = current_time( 'mysql', true );
		$data = array_merge(
			$this->only( $quote, array_diff_key( self::QUOTE_FIELDS, array( 'status' => '' ) ) ),
			array(
				'status'      => 'new',
				'created_gmt' => $now,
				'updated_gmt' => $now,
			)
		);
		$id   = $this->quiet(
			static function ( \wpdb $wpdb ) use ( $data ) {
				return false === $wpdb->insert( Lifecycle::quotes_table(), $data ) ? 0 : (int) $wpdb->insert_id;
			}
		);
		if ( ! $id ) {
			return $this->db_error();
		}
		if ( $lines && ! $this->insert_lines( $id, $lines ) ) {
			$error = $this->db_error();
			$this->delete( array( $id ) );
			return $error;
		}
		return $id;
	}

	/**
	 * One quote, or null.
	 *
	 * @param int $id Quote id.
	 * @return array<string,mixed>|null
	 */
	public function get( int $id ): ?array {
		return $this->row( 'SELECT * FROM ' . Lifecycle::quotes_table() . ' WHERE id = %d', array( $id ) );
	}

	/**
	 * The quote with this token hash, or null.
	 *
	 * @param string $hash Token hash.
	 * @return array<string,mixed>|null
	 */
	public function find_by_token_hash( string $hash ): ?array {
		if ( '' === $hash ) {
			return null;
		}
		return $this->row( 'SELECT * FROM ' . Lifecycle::quotes_table() . ' WHERE token_hash = %s', array( $hash ) );
	}

	/**
	 * A quote's lines, by id ascending.
	 *
	 * @param int $quote_id Quote id.
	 * @return array<int,array<string,mixed>>
	 */
	public function lines( int $quote_id ): array {
		return $this->rows( 'SELECT * FROM ' . Lifecycle::lines_table() . ' WHERE quote_id = %d ORDER BY id ASC', array( $quote_id ) );
	}

	/**
	 * Update allowed columns of a quote; other keys are ignored. Always moves updated_gmt.
	 *
	 * @param int                 $id     Quote id.
	 * @param array<string,mixed> $fields Columns.
	 */
	public function update( int $id, array $fields ): bool {
		$data = $this->only( $fields, self::QUOTE_FIELDS ) + array( 'updated_gmt' => current_time( 'mysql', true ) );
		return false !== $this->quiet(
			static function ( \wpdb $wpdb ) use ( $id, $data ) {
				return $wpdb->update( Lifecycle::quotes_table(), $data, array( 'id' => $id ), null, array( '%d' ) );
			}
		);
	}

	/**
	 * Update quantity, unit price and stock snapshot of a quote's lines. Lines of other quotes are ignored.
	 *
	 * @param int                            $quote_id   Quote id.
	 * @param array<int,array<string,mixed>> $by_line_id Line id => columns.
	 */
	public function update_lines( int $quote_id, array $by_line_id ): bool {
		$ok = true;
		foreach ( $by_line_id as $line_id => $fields ) {
			$data = $this->only( $fields, array_intersect_key( self::LINE_FIELDS, array_flip( self::LINE_UPDATES ) ) );
			if ( ! $data ) {
				continue;
			}
			$result = $this->quiet(
				static function ( \wpdb $wpdb ) use ( $quote_id, $line_id, $data ) {
					$where = array(
						'id'       => (int) $line_id,
						'quote_id' => $quote_id,
					);
					return $wpdb->update( Lifecycle::lines_table(), $data, $where, null, array( '%d', '%d' ) );
				}
			);
			$ok     = $ok && false !== $result;
		}
		return $this->update( $quote_id, array() ) && $ok;
	}

	/**
	 * Move a quote from one status to another in one statement; true only when this call moved it.
	 *
	 * @param int                 $id     Quote id.
	 * @param string              $from   Expected current status.
	 * @param string              $to     New status.
	 * @param array<string,mixed> $fields More columns to write (same allow-list as update()).
	 */
	public function compare_and_set_status( int $id, string $from, string $to, array $fields = array() ): bool {
		$data  = array_merge(
			$this->only( $fields, self::QUOTE_FIELDS ),
			array(
				'status'      => $to,
				'updated_gmt' => current_time( 'mysql', true ),
			)
		);
		$where = array(
			'id'     => $id,
			'status' => $from,
		);
		return 1 === $this->quiet(
			static function ( \wpdb $wpdb ) use ( $data, $where ) {
				return $wpdb->update( Lifecycle::quotes_table(), $data, $where, null, array( '%d', '%s' ) );
			}
		);
	}

	/**
	 * One page of quotes, newest first, with the total for the same filter (SPEC F3).
	 *
	 * @param array<string,mixed> $args status, search, page (1-based), per_page (≤ 100).
	 * @return array{rows: array<int,array<string,mixed>>, total: int}
	 */
	public function list( array $args = array() ): array {
		$per_page               = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$page                   = max( 1, (int) ( $args['page'] ?? 1 ) );
		list( $where, $values ) = $this->list_where( (string) ( $args['status'] ?? '' ), trim( (string) ( $args['search'] ?? '' ) ) );

		$table = Lifecycle::quotes_table();
		$rows  = $this->rows(
			"SELECT * FROM {$table} WHERE {$where} ORDER BY created_gmt DESC, id DESC LIMIT %d OFFSET %d",
			array_merge( $values, array( $per_page, ( $page - 1 ) * $per_page ) )
		);
		$total = $this->scalar( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $values );
		return array(
			'rows'  => $rows,
			'total' => (int) $total,
		);
	}

	/**
	 * Number of quotes per status; every status is present.
	 *
	 * @return array<string,int>
	 */
	public function counts_by_status(): array {
		$counts = array_fill_keys( self::STATUSES, 0 );
		$rows   = $this->rows( 'SELECT status, COUNT(*) AS n FROM ' . Lifecycle::quotes_table() . ' GROUP BY status' );
		foreach ( $rows as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * Totals of quotes' lines in one query: quote id => sum of quantity × unit price, or null when a line is
	 * unpriced or the quote has no lines (the Quotes list).
	 *
	 * @param int[] $quote_ids Quote ids.
	 * @return array<int,string|null>
	 */
	public function totals( array $quote_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $quote_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$totals = array_fill_keys( $ids, null );
		$in     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql    = 'SELECT quote_id, SUM(quantity * unit_price) AS total, SUM(unit_price IS NULL) AS unpriced FROM '
			. Lifecycle::lines_table() . " WHERE quote_id IN ({$in}) GROUP BY quote_id";
		foreach ( $this->rows( $sql, $ids ) as $row ) {
			$totals[ (int) $row['quote_id'] ] = (int) $row['unpriced'] > 0 || null === $row['total'] ? null : (string) $row['total'];
		}
		return $totals;
	}

	/**
	 * Quote ids for an email address, by id ascending (privacy exporter and eraser).
	 *
	 * @param string $email  Email (case-insensitive by the table's collation).
	 * @param int    $limit  Page size.
	 * @param int    $offset Offset.
	 * @return int[]
	 */
	public function ids_by_email( string $email, int $limit, int $offset = 0 ): array {
		$sql = 'SELECT id FROM ' . Lifecycle::quotes_table() . ' WHERE email = %s ORDER BY id ASC LIMIT %d OFFSET %d';
		return array_map( 'intval', array_column( $this->rows( $sql, array( $email, max( 0, $limit ), max( 0, $offset ) ) ), 'id' ) );
	}

	/**
	 * Quotes for an email created at or after a time, newest first (Request\FormHandler's double-click check).
	 *
	 * @param string $email     Email.
	 * @param string $since_gmt GMT datetime, 'Y-m-d H:i:s'.
	 * @return array<int,array<string,mixed>>
	 */
	public function recent_by_email( string $email, string $since_gmt ): array {
		$sql = 'SELECT id, note FROM ' . Lifecycle::quotes_table() . ' WHERE email = %s AND created_gmt >= %s ORDER BY id DESC LIMIT 5';
		return $this->rows( $sql, array( $email, $since_gmt ) );
	}

	/**
	 * Sent and Accepted quotes whose expiry has come, oldest expiry first (Order\ExpiryGuard's daily run).
	 *
	 * @param string $now_gmt GMT datetime, 'Y-m-d H:i:s'.
	 * @param int    $limit   Most rows to return.
	 * @return array<int,array<string,mixed>>
	 */
	public function due_to_expire( string $now_gmt, int $limit ): array {
		$sql = 'SELECT * FROM ' . Lifecycle::quotes_table()
			. " WHERE status IN ('sent','accepted') AND expires_gmt IS NOT NULL AND expires_gmt <= %s ORDER BY expires_gmt ASC, id ASC LIMIT %d";
		return $this->rows( $sql, array( $now_gmt, max( 0, $limit ) ) );
	}

	/**
	 * Sent and Accepted quotes not yet reminded whose expiry falls in (now, until], soonest first (Mail\ExpiryReminders).
	 *
	 * @param string $now_gmt   GMT datetime, 'Y-m-d H:i:s'.
	 * @param string $until_gmt GMT datetime, 'Y-m-d H:i:s'.
	 * @param int    $limit     Most rows to return.
	 * @return array<int,array<string,mixed>>
	 */
	public function due_for_reminder( string $now_gmt, string $until_gmt, int $limit ): array {
		$sql = 'SELECT * FROM ' . Lifecycle::quotes_table()
			. " WHERE status IN ('sent','accepted') AND reminded IS NULL AND expires_gmt > %s AND expires_gmt <= %s ORDER BY expires_gmt ASC, id ASC LIMIT %d";
		return $this->rows( $sql, array( $now_gmt, $until_gmt, max( 0, $limit ) ) );
	}

	/**
	 * Ids of quotes of any status last changed before a time, oldest change first, then by id (Privacy\Handlers'
	 * retention purge). No index on updated_gmt: the row cap keeps the scan small.
	 *
	 * @param string $before_gmt GMT datetime, 'Y-m-d H:i:s'.
	 * @param int    $limit      Most ids to return.
	 * @return int[]
	 */
	public function stale_ids( string $before_gmt, int $limit ): array {
		$sql = 'SELECT id FROM ' . Lifecycle::quotes_table() . ' WHERE updated_gmt < %s ORDER BY updated_gmt ASC, id ASC LIMIT %d';
		return array_map( 'intval', array_column( $this->rows( $sql, array( $before_gmt, max( 0, $limit ) ) ), 'id' ) );
	}

	/**
	 * Delete quotes and their lines.
	 *
	 * @param int[] $ids Quote ids.
	 * @return int Quotes deleted.
	 */
	public function delete( array $ids ): int {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return 0;
		}
		$in     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$lines  = $this->prepare( 'DELETE FROM ' . Lifecycle::lines_table() . " WHERE quote_id IN ({$in})", $ids );
		$quotes = $this->prepare( 'DELETE FROM ' . Lifecycle::quotes_table() . " WHERE id IN ({$in})", $ids );
		return (int) $this->quiet(
			static function ( \wpdb $wpdb ) use ( $lines, $quotes ) {
				$wpdb->query( $lines );
				return $wpdb->query( $quotes );
			}
		);
	}

	/**
	 * Delete some lines of one quote; lines of other quotes are ignored.
	 *
	 * @param int   $quote_id Quote id.
	 * @param int[] $line_ids Line ids.
	 */
	public function delete_lines( int $quote_id, array $line_ids ): bool {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $line_ids ) ) ) );
		if ( ! $ids ) {
			return true;
		}
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql = $this->prepare( 'DELETE FROM ' . Lifecycle::lines_table() . " WHERE quote_id = %d AND id IN ({$in})", array_merge( array( $quote_id ), $ids ) );
		return false !== $this->quiet(
			static function ( \wpdb $wpdb ) use ( $sql ) {
				return $wpdb->query( $sql );
			}
		);
	}

	/**
	 * Number of quotes.
	 */
	public function count(): int {
		return (int) $this->scalar( 'SELECT COUNT(*) FROM ' . Lifecycle::quotes_table() );
	}

	/**
	 * At the cap, purge the oldest finished quotes; still full means refuse (SPEC §9).
	 *
	 * @return true|WP_Error
	 */
	private function make_room() {
		$count = $this->scalar( 'SELECT COUNT(*) FROM ' . Lifecycle::quotes_table() );
		if ( null === $count ) {
			return $this->db_error();
		}
		if ( (int) $count < $this->row_cap ) {
			return true;
		}
		$in  = implode( ',', array_fill( 0, count( self::FINISHED ), '%s' ) );
		$sql = 'SELECT id FROM ' . Lifecycle::quotes_table() . " WHERE status IN ({$in}) ORDER BY created_gmt ASC, id ASC LIMIT %d";
		$this->delete( array_column( $this->rows( $sql, array_merge( self::FINISHED, array( self::PURGE_BATCH ) ) ), 'id' ) );
		if ( $this->count() >= $this->row_cap ) {
			return new WP_Error( 'perfquote_full', __( 'The store cannot take more quote requests right now.', 'performant-request-a-quote' ) );
		}
		return true;
	}

	/**
	 * Insert all lines of a quote in one statement.
	 *
	 * @param int                            $quote_id Quote id.
	 * @param array<int,array<string,mixed>> $lines    Line columns.
	 */
	private function insert_lines( int $quote_id, array $lines ): bool {
		$tuples = array();
		$values = array();
		foreach ( $lines as $line ) {
			$cells    = array( '%d' );
			$values[] = $quote_id;
			foreach ( self::LINE_FIELDS as $column => $format ) {
				$value = $line[ $column ] ?? ( 'variation_id' === $column ? 0 : null );
				if ( null === $value ) {
					$cells[] = 'NULL';
					continue;
				}
				$cells[]  = $format;
				$values[] = $value;
			}
			$tuples[] = '(' . implode( ',', $cells ) . ')';
		}
		$sql = 'INSERT INTO ' . Lifecycle::lines_table() . ' (quote_id,' . implode( ',', array_keys( self::LINE_FIELDS ) ) . ') VALUES ' . implode( ',', $tuples );
		$sql = $this->prepare( $sql, $values );
		return false !== $this->quiet(
			static function ( \wpdb $wpdb ) use ( $sql ) {
				return $wpdb->query( $sql );
			}
		);
	}

	/**
	 * WHERE clause and values for list().
	 *
	 * @param string $status Status or ''.
	 * @param string $search Search or ''.
	 * @return array{0:string,1:array<int,mixed>}
	 */
	private function list_where( string $status, string $search ): array {
		global $wpdb;
		$where  = array( '1=1' );
		$values = array();
		if ( '' !== $status ) {
			$where[]  = 'status = %s';
			$values[] = $status;
		}
		if ( '' !== $search ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$match  = array( 'name LIKE %s', 'email LIKE %s' );
			$values = array_merge( $values, array( $like, $like ) );
			if ( preg_match( '/^#?(\d+)$/', $search, $number ) ) {
				$match[]  = 'id = %d';
				$values[] = (int) $number[1];
			}
			$where[] = '(' . implode( ' OR ', $match ) . ')';
		}
		return array( implode( ' AND ', $where ), $values );
	}

	/**
	 * Run database work with errors suppressed, then restore the previous setting.
	 *
	 * @param callable $work Receives $wpdb.
	 * @return mixed What $work returns.
	 */
	private function quiet( callable $work ) {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			return $work( $wpdb );
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * Rows of a query, integer columns cast; [] on error.
	 *
	 * @param string           $sql    SQL with placeholders.
	 * @param array<int,mixed> $values Values.
	 * @return array<int,array<string,mixed>>
	 */
	private function rows( string $sql, array $values = array() ): array {
		$sql  = $this->prepare( $sql, $values );
		$rows = $this->quiet(
			static function ( \wpdb $wpdb ) use ( $sql ) {
				return $wpdb->get_results( $sql, ARRAY_A );
			}
		);
		return is_array( $rows ) ? array_map( array( $this, 'cast' ), $rows ) : array();
	}

	/**
	 * The first row of a query, or null.
	 *
	 * @param string           $sql    SQL with placeholders.
	 * @param array<int,mixed> $values Values.
	 * @return array<string,mixed>|null
	 */
	private function row( string $sql, array $values ): ?array {
		$rows = $this->rows( $sql . ' LIMIT 1', $values );
		return $rows ? $rows[0] : null;
	}

	/**
	 * One value of a query, or null on error.
	 *
	 * @param string           $sql    SQL with placeholders.
	 * @param array<int,mixed> $values Values.
	 * @return string|null
	 */
	private function scalar( string $sql, array $values = array() ): ?string {
		$sql = $this->prepare( $sql, $values );
		return $this->quiet(
			static function ( \wpdb $wpdb ) use ( $sql ) {
				$value = $wpdb->get_var( $sql );
				return '' === $wpdb->last_error && null !== $value ? (string) $value : null;
			}
		);
	}

	/**
	 * SQL with its placeholders filled; the only place values enter a query.
	 *
	 * @param string           $sql    SQL with placeholders; only our table names are concatenated in.
	 * @param array<int,mixed> $values Values.
	 */
	private function prepare( string $sql, array $values ): string {
		global $wpdb;
		if ( ! $values ) {
			return $sql;
		}
		return (string) $wpdb->prepare( $sql, $values );
	}

	/**
	 * Integer columns as ints; NULL stays null.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return array<string,mixed>
	 */
	private function cast( array $row ): array {
		foreach ( array_intersect( self::INT_COLUMNS, array_keys( $row ) ) as $column ) {
			$row[ $column ] = null === $row[ $column ] ? null : (int) $row[ $column ];
		}
		return $row;
	}

	/**
	 * Only the allowed keys of $fields.
	 *
	 * @param array<string,mixed> $fields  Input.
	 * @param array<string,mixed> $allowed Allowed keys.
	 * @return array<string,mixed>
	 */
	private function only( array $fields, array $allowed ): array {
		return array_intersect_key( $fields, $allowed );
	}

	/**
	 * The last database error as a WP_Error.
	 */
	private function db_error(): WP_Error {
		global $wpdb;
		return new WP_Error( 'perfquote_db', $wpdb->last_error ? $wpdb->last_error : __( 'The quote could not be stored.', 'performant-request-a-quote' ) );
	}
}
