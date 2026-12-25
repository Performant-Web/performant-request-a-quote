<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\RequestAQuote
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfquote_like  = '%' . $wpdb->esc_like( 'perfquote' ) . '%';
$perfquote_found = array();
$perfquote_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfquote_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfquote_found[] = $where . ':' . $name;
	}
};

$perfquote_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfquote_sites as $perfquote_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfquote_site );
	}
	$perfquote_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfquote_like ) );
	$perfquote_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfquote_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfquote_hooks ) {
		foreach ( array_keys( (array) $perfquote_hooks ) as $perfquote_hook ) {
			if ( false !== strpos( (string) $perfquote_hook, 'perfquote' ) ) {
				$perfquote_found[] = 'cron:' . $perfquote_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfquote_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfquote' ) . '%' ) );
	$perfquote_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfquote_groups ) ) ) ) {
		$perfquote_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfquote_groups} WHERE slug LIKE %s", $perfquote_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfquote_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfquote_like ) );
}
$perfquote_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfquote_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfquote*' ) as $perfquote_path ) {
	$perfquote_found[] = 'uploads:' . basename( (string) $perfquote_path );
}

$perfquote_found = array_values( array_unique( $perfquote_found ) );
sort( $perfquote_found );
echo wp_json_encode( $perfquote_found );
