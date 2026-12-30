<?php
/**
 * Plugin Name:       Performant Request a Quote
 * Description:       Shoppers ask for a price; you answer with prices and an expiry, and they accept and pay through normal WooCommerce checkout.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * WC requires at least: 11.2
 * WC tested up to:     11.4.2
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-request-a-quote
 *
 * @package Performant\RequestAQuote
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFQUOTE_VERSION', '0.1.0' );
define( 'PERFQUOTE_FILE', __FILE__ );
define( 'PERFQUOTE_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\RequestAQuote\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\RequestAQuote\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\RequestAQuote\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Performant\RequestAQuote\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\RequestAQuote\Lifecycle::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Performant\RequestAQuote\Plugin::class, 'boot' ) );
