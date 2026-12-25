<?php
/**
 * Dependencies of the quote page block's editor script (no build step).
 *
 * @package Performant\RequestAQuote
 */

defined( 'ABSPATH' ) || exit;

return array(
	'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-server-side-render', 'wp-block-editor' ),
	'version'      => PERFQUOTE_VERSION,
);
