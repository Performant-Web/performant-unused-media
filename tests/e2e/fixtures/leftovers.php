<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\UnusedMedia
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfum_like  = '%' . $wpdb->esc_like( 'perfum' ) . '%';
$perfum_found = array();
$perfum_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfum_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfum_found[] = $where . ':' . $name;
	}
};

$perfum_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfum_sites as $perfum_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfum_site );
	}
	$perfum_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfum_like ) );
	$perfum_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfum_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfum_hooks ) {
		foreach ( array_keys( (array) $perfum_hooks ) as $perfum_hook ) {
			if ( false !== strpos( (string) $perfum_hook, 'perfum' ) ) {
				$perfum_found[] = 'cron:' . $perfum_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfum_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfum' ) . '%' ) );
	$perfum_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfum_groups ) ) ) ) {
		$perfum_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfum_groups} WHERE slug LIKE %s", $perfum_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfum_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfum_like ) );
}
$perfum_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfum_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfum*' ) as $perfum_path ) {
	$perfum_found[] = 'uploads:' . basename( (string) $perfum_path );
}

$perfum_found = array_values( array_unique( $perfum_found ) );
sort( $perfum_found );
echo wp_json_encode( $perfum_found );
