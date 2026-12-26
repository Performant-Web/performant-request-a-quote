<?php
/**
 * Test-only: lets form.spec send the request form without waiting for the 3-second minimum.
 * The token route answers with a token issued ten seconds ago, so SpamGuard's timing check passes with no real wait.
 * form.spec copies this file into wp-content/mu-plugins and removes it afterwards; tests/ never ships (.distignore).
 *
 * @package Performant\RequestAQuote
 */

add_filter(
	'rest_request_after_callbacks',
	static function ( $response, $handler, $request ) {
		if ( 'GET' !== $request->get_method() || '/performant-quote/v1/token' !== $request->get_route() ) {
			return $response;
		}
		$guard = new Performant\RequestAQuote\Request\SpamGuard();
		return new WP_REST_Response(
			array(
				'token'    => $guard->issue_token( time() - 10 ),
				'honeypot' => $guard->honeypot_name(),
			)
		);
	},
	10,
	3
);
