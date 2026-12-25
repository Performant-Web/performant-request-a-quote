<?php
/**
 * Uninstall: each site drops its tables and options unless Keep data is on (SPEC §14).
 *
 * @package Performant\RequestAQuote
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// The plugin never ran on this site, so it stored nothing.
if ( ! Performant\RequestAQuote\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\RequestAQuote\Autoloader::register( __DIR__ . '/src' );

Performant\RequestAQuote\Lifecycle::uninstall();
