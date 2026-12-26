<?php
/**
 * Request\FormHandler: validates and stores a quote request (SPEC §9, F2).
 *
 * @package Performant\RequestAQuote
 */

namespace Performant\RequestAQuote\Request;

use Performant\RequestAQuote\Admin\Problems;
use Performant\RequestAQuote\Lifecycle;
use Performant\RequestAQuote\Quote\Repository;

/**
 * Turns a submitted request into a New quote. Order of work: spam check, fields, lines, store, then the
 * `perfquote_request_created` action (emails listen to it). Public by design: guests and users alike.
 */
final class FormHandler {

	const NAME_MAX       = 200;
	const EMAIL_MAX      = 100;
	const NOTE_MAX       = 2000;
	const LINES_MAX      = 100;
	const QUANTITY_MAX   = 9999;
	const REPEAT_SECS    = 10;
	const REST_NAMESPACE = 'performant-quote/v1';
	const UNSUPPORTED    = array( 'subscription', 'variable-subscription', 'composite' );

	/**
	 * Where quotes are stored.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * The spam checks.
	 *
	 * @var SpamGuard
	 */
	private $guard;

	/**
	 * Builds the handler.
	 *
	 * @param Repository $repository Quotes.
	 * @param SpamGuard  $guard      Spam checks.
	 */
	public function __construct( Repository $repository, SpamGuard $guard ) {
		$this->repository = $repository;
		$this->guard      = $guard;
	}

	/**
	 * Handle one submission.
	 *
	 * @param array<string,mixed> $input name, email, note, lines, form_token and the honeypot field.
	 * @param string|null         $ip    Visitor IP; null reads REMOTE_ADDR.
	 * @return array{status: string, message: string, field?: string, dropped: int[]}
	 */
	public function handle( array $input, ?string $ip = null ): array {
		$ip    = null === $ip ? $this->remote_ip() : $ip;
		$email = sanitize_email( $this->text( $input, 'email' ) );
		if ( '' !== $this->guard->check( $input, $email, $ip ) ) {
			return $this->result( 'refused', __( 'Your request could not be sent. Please try again in a few minutes.', 'performant-request-a-quote' ) );
		}
		$fields = $this->fields( $input, $email );
		if ( isset( $fields['invalid'] ) ) {
			return $fields['invalid'];
		}
		$lines = $this->merge( $input['lines'] ?? array() );
		if ( count( $lines ) > self::LINES_MAX ) {
			return $this->invalid( 'lines', __( 'A quote request can have at most 100 products.', 'performant-request-a-quote' ) );
		}
		if ( ! Lifecycle::ready() ) {
			return $this->result( 'error', $this->save_failed() );
		}
		list( $kept, $dropped ) = $this->resolve( $lines );
		if ( ! $kept ) {
			return $this->result( 'empty', __( 'Your quote list is empty.', 'performant-request-a-quote' ), $dropped );
		}
		if ( $this->is_repeat( $fields, $kept ) ) {
			return $this->result( 'sent', __( 'Request sent', 'performant-request-a-quote' ), $dropped );
		}
		return $this->store( $fields, $kept, $dropped, $ip );
	}

	/**
	 * Register the two public routes (SPEC §9 Hooks and REST). Public by design: the form is protected by the
	 * spam checks, and the only thing it can create is a New quote.
	 */
	public function register_routes(): void {
		$ns = self::REST_NAMESPACE;
		register_rest_route(
			$ns,
			'/token',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_token' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			$ns,
			'/request',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_request' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'name'       => array(
						'type'     => 'string',
						'required' => true,
					),
					'email'      => array(
						'type'     => 'string',
						'required' => true,
					),
					'note'       => array(
						'type'    => 'string',
						'default' => '',
					),
					'form_token' => array(
						'type'     => 'string',
						'required' => true,
					),
					'lines'      => array(
						'type'     => 'array',
						'required' => true,
						'maxItems' => self::LINES_MAX,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'product_id'   => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'variation_id' => array(
									'type'    => 'integer',
									'minimum' => 0,
									'default' => 0,
								),
								'quantity'     => array(
									'type'    => 'integer',
									'minimum' => 1,
									'maximum' => self::QUANTITY_MAX,
								),
							),
							'required'   => array( 'product_id', 'quantity' ),
						),
					),
				),
			)
		);
		add_filter( 'rest_post_dispatch', array( $this, 'no_store' ), 10, 3 );
	}

	/**
	 * GET token: a signed form token and the honeypot field name. Stores nothing.
	 */
	public function rest_token(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'token'    => $this->guard->issue_token(),
				'honeypot' => $this->guard->honeypot_name(),
			)
		);
	}

	/**
	 * POST request: run the form and map the result to HTTP. Nothing about the stored quote is returned.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_request( \WP_REST_Request $request ) {
		$result = $this->handle( (array) $request->get_params() );
		$status = $result['status'];
		if ( 'sent' === $status ) {
			return new \WP_REST_Response(
				array(
					'message' => $result['message'],
					'dropped' => $result['dropped'],
				),
				201
			);
		}
		$map  = array(
			'invalid' => array( 'perfquote_invalid', 400 ),
			'empty'   => array( 'perfquote_empty', 400 ),
			'refused' => array( 'perfquote_not_sent', 400 ),
			'full'    => array( 'perfquote_full', 503 ),
		);
		$spec = $map[ $status ] ?? array( 'perfquote_error', 500 );
		$data = array(
			'status'  => $spec[1],
			'dropped' => $result['dropped'],
		);
		if ( isset( $result['field'] ) ) {
			$data['field'] = $result['field'];
		}
		return new \WP_Error( $spec[0], $result['message'], $data );
	}

	/**
	 * Keep a page cache from storing any response of the two routes.
	 *
	 * @param \WP_HTTP_Response $response Response.
	 * @param \WP_REST_Server   $server   Server.
	 * @param \WP_REST_Request  $request  Request.
	 * @return \WP_HTTP_Response
	 */
	public function no_store( $response, $server, $request ) {
		unset( $server );
		if ( 0 === strpos( $request->get_route(), '/' . self::REST_NAMESPACE . '/' ) ) {
			$response->header( 'Cache-Control', 'no-store, private' );
			$response->header( 'X-Robots-Tag', 'noindex' );
		}
		return $response;
	}

	/**
	 * Store the quote, count it against the rate limit and fire the action.
	 *
	 * @param array<string,string>           $fields  name, email, note.
	 * @param array<int,array<string,mixed>> $kept    Lines to store.
	 * @param array<int,string>              $dropped Product id => name.
	 * @param string                         $ip      Visitor IP.
	 * @return array{status: string, message: string, dropped: int[]}
	 */
	private function store( array $fields, array $kept, array $dropped, string $ip ): array {
		$quote = $fields + array(
			'currency'           => get_woocommerce_currency(),
			'prices_include_tax' => wc_prices_include_tax() ? 1 : 0,
		);
		$id    = $this->repository->create( $quote, $kept );
		if ( is_wp_error( $id ) ) {
			if ( 'perfquote_full' !== $id->get_error_code() ) {
				return $this->result( 'error', $this->save_failed() );
			}
			Problems::record_full();
			return $this->result( 'full', __( "This store can't take quote requests right now. Please contact the store directly.", 'performant-request-a-quote' ) );
		}
		$this->guard->record( $fields['email'], $ip );
		do_action( 'perfquote_request_created', $id );
		return $this->result( 'sent', __( 'Request sent', 'performant-request-a-quote' ), $dropped );
	}

	/**
	 * Sanitized name, email and note, or ['invalid' => result].
	 *
	 * @param array<string,mixed> $input Submission.
	 * @param string              $email Sanitized email.
	 * @return array<string,mixed>
	 */
	private function fields( array $input, string $email ): array {
		$name = sanitize_text_field( $this->text( $input, 'name' ) );
		$note = sanitize_textarea_field( $this->text( $input, 'note' ) );
		if ( '' === $name || mb_strlen( $name ) > self::NAME_MAX ) {
			return array( 'invalid' => $this->invalid( 'name', __( 'Please enter your name.', 'performant-request-a-quote' ) ) );
		}
		if ( '' === $email || mb_strlen( $email ) > self::EMAIL_MAX || ! is_email( $email ) ) {
			return array( 'invalid' => $this->invalid( 'email', __( 'Please enter a valid email address.', 'performant-request-a-quote' ) ) );
		}
		if ( mb_strlen( $note ) > self::NOTE_MAX ) {
			return array( 'invalid' => $this->invalid( 'note', __( 'Your note is too long. Please keep it under 2,000 characters.', 'performant-request-a-quote' ) ) );
		}
		return array(
			'name'  => $name,
			'email' => $email,
			'note'  => $note,
		);
	}

	/**
	 * Submitted lines with the same product and variation merged, quantities added and kept within 1 to 9,999.
	 *
	 * @param mixed $raw Submitted lines.
	 * @return array<string,array{product_id:int,variation_id:int,quantity:int}>
	 */
	private function merge( $raw ): array {
		$lines = array();
		foreach ( is_array( $raw ) ? $raw : array() as $line ) {
			if ( ! is_array( $line ) || ! is_scalar( $line['product_id'] ?? null ) || (int) $line['product_id'] < 1 ) {
				continue;
			}
			$product   = (int) $line['product_id'];
			$variation = is_scalar( $line['variation_id'] ?? null ) ? max( 0, (int) $line['variation_id'] ) : 0;
			$quantity  = is_scalar( $line['quantity'] ?? null ) ? (int) $line['quantity'] : 1;
			$key       = $product . ':' . $variation;
			$previous  = isset( $lines[ $key ] ) ? $lines[ $key ]['quantity'] : 0;

			$lines[ $key ] = array(
				'product_id'   => $product,
				'variation_id' => $variation,
				'quantity'     => min( self::QUANTITY_MAX, max( 1, $previous + max( 1, $quantity ) ) ),
			);
		}
		return $lines;
	}

	/**
	 * Lines that can be quoted, with their name snapshot, and the products left out.
	 *
	 * @param array<string,array{product_id:int,variation_id:int,quantity:int}> $lines Merged lines.
	 * @return array{0: array<int,array<string,mixed>>, 1: array<int,string>}
	 */
	private function resolve( array $lines ): array {
		$ids = array();
		foreach ( $lines as $line ) {
			$ids[] = $line['product_id'];
			$ids[] = $line['variation_id'];
		}
		_prime_post_caches( array_values( array_unique( array_filter( $ids ) ) ) );

		$kept    = array();
		$dropped = array();
		foreach ( $lines as $line ) {
			$product = wc_get_product( $line['product_id'] );
			$item    = $product ? $this->item( $product, $line['variation_id'] ) : null;
			if ( null === $item ) {
				$dropped[ $line['product_id'] ] = $product ? $product->get_name() : '';
				continue;
			}
			$kept[] = $line + array( 'name' => $item->get_name() );
		}
		return array( $kept, $dropped );
	}

	/**
	 * The product or variation a line quotes, or null when it can't be quoted.
	 *
	 * @param \WC_Product $product      Product.
	 * @param int         $variation_id Variation id or 0.
	 */
	private function item( \WC_Product $product, int $variation_id ): ?\WC_Product {
		if ( 'publish' !== $product->get_status() || in_array( $product->get_type(), self::UNSUPPORTED, true ) ) {
			return null;
		}
		if ( ! $product->is_type( 'variable' ) ) {
			return 0 === $variation_id ? $product : null;
		}
		$variation = $variation_id ? wc_get_product( $variation_id ) : null;
		if ( ! $variation instanceof \WC_Product_Variation || $variation->get_parent_id() !== $product->get_id() || 'publish' !== $variation->get_status() ) {
			return null;
		}
		return $variation;
	}

	/**
	 * Whether the same request (email, note, lines) was stored in the last few seconds: a double click.
	 *
	 * @param array<string,string>           $fields name, email, note.
	 * @param array<int,array<string,mixed>> $kept   Lines to store.
	 */
	private function is_repeat( array $fields, array $kept ): bool {
		if ( ! $this->guard->seen( $fields['email'] ) ) {
			return false; // A stored request is always recorded: no record, no repeat, no query.
		}
		$since = gmdate( 'Y-m-d H:i:s', time() - self::REPEAT_SECS );
		$want  = $this->signature( $kept );
		foreach ( $this->repository->recent_by_email( $fields['email'], $since ) as $quote ) {
			if ( (string) $quote['note'] === $fields['note'] && $this->signature( $this->repository->lines( (int) $quote['id'] ) ) === $want ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Lines as a sorted list of "product:variation:quantity", for comparison.
	 *
	 * @param array<int,array<string,mixed>> $lines Lines.
	 * @return string[]
	 */
	private function signature( array $lines ): array {
		$keys = array();
		foreach ( $lines as $line ) {
			$keys[] = (int) $line['product_id'] . ':' . (int) $line['variation_id'] . ':' . (int) $line['quantity'];
		}
		sort( $keys );
		return $keys;
	}

	/**
	 * A result with one line per dropped product after the message.
	 *
	 * @param string            $status  Status.
	 * @param string            $message Message.
	 * @param array<int,string> $dropped Product id => name ('' when the product no longer exists).
	 * @return array{status: string, message: string, dropped: int[]}
	 */
	private function result( string $status, string $message, array $dropped = array() ): array {
		$messages = array( $message );
		foreach ( $dropped as $name ) {
			/* translators: %s: product name. */
			$messages[] = sprintf( __( '%s is no longer available and was left out of your request.', 'performant-request-a-quote' ), '' !== $name ? $name : __( 'A product', 'performant-request-a-quote' ) );
		}
		return array(
			'status'  => $status,
			'message' => implode( "\n", $messages ),
			'dropped' => array_map( 'intval', array_keys( $dropped ) ),
		);
	}

	/**
	 * An `invalid` result naming the field.
	 *
	 * @param string $field   name, email, note or lines.
	 * @param string $message Message.
	 * @return array{status: string, message: string, field: string, dropped: int[]}
	 */
	private function invalid( string $field, string $message ): array {
		return array( 'field' => $field ) + $this->result( 'invalid', $message );
	}

	/**
	 * The message for a database error.
	 */
	private function save_failed(): string {
		return __( 'Your request could not be saved. Please try again.', 'performant-request-a-quote' );
	}

	/**
	 * A submitted string field, or ''.
	 *
	 * @param array<string,mixed> $input Submission.
	 * @param string              $key   Field.
	 */
	private function text( array $input, string $key ): string {
		return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : '';
	}

	/**
	 * The visitor's IP from REMOTE_ADDR, or '' when it isn't a valid address.
	 */
	private function remote_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return false === filter_var( $ip, FILTER_VALIDATE_IP ) ? '' : $ip;
	}
}
