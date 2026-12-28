<?php
/**
 * Uninstall: removes the plugin's own data, per site, as SPEC §9 Data and §14 say. It never deletes a media
 * file or entry: held files only lose their flag.
 *
 * Always removed: the options (the automatic scan's interval and the file listing's state and lock too), any
 * scheduled step or automatic scan, and once per network the network scan's state and step. Removed unless
 * that site's "Keep data" option (`perfum_keep_data`) is '1': the four tables (the file listing's too) and
 * the `_perfum_held` meta. The listed files themselves are never touched.
 *
 * It does not load the plugin, so it lists the stored names itself; UninstallTest checks that they equal
 * Lifecycle::stored().
 *
 * @package Performant\UnusedMedia
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- dropping our own tables and our own scheduler rows.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$perfum_stored = array(
	'options'      => array( 'perfum_scan', 'perfum_lock_scan', 'perfum_keep_data', 'perfum_db_version', 'perfum_install_error', 'perfum_schedule', 'perfum_orphans', 'perfum_lock_orphans' ),
	'site_options' => array( 'perfum_network_scan' ),
	'tables'       => array( 'perfum_results', 'perfum_evidence', 'perfum_deleted', 'perfum_orphans' ),
	'meta'         => array( '_perfum_held' ),
);

$perfum_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );

global $wpdb;
foreach ( $perfum_sites as $perfum_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfum_site );
	}

	// The job runner's step (Core\Jobs::HOOK, group Core\Jobs::GROUP), the network scan's step
	// (Admin\NetworkScreen::HOOK, queued on the main site) and the automatic scan (Scan\Schedule::HOOK).
	foreach ( array( 'perfum_job_step', 'perfum_network_step' ) as $perfum_hook ) {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $perfum_hook );
		}
		wp_unschedule_hook( $perfum_hook );
	}
	wp_unschedule_hook( 'perfum_scheduled_scan' );
	$perfum_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfum_groups ) ) ) ) {
		// Our finished actions and their group row: Action Scheduler keeps them after unscheduling.
		$perfum_group = (int) $wpdb->get_var( $wpdb->prepare( "SELECT group_id FROM {$perfum_groups} WHERE slug = %s", 'perfum' ) );
		if ( $perfum_group ) {
			$wpdb->query( $wpdb->prepare( "DELETE l FROM {$wpdb->prefix}actionscheduler_logs l JOIN {$wpdb->prefix}actionscheduler_actions a ON a.action_id = l.action_id WHERE a.group_id = %d", $perfum_group ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE group_id = %d", $perfum_group ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$perfum_groups} WHERE group_id = %d", $perfum_group ) );
		}
	}

	if ( '1' !== get_option( 'perfum_keep_data' ) ) {
		foreach ( $perfum_stored['tables'] as $perfum_table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->prefix . $perfum_table . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- our own table names.
		}
		foreach ( $perfum_stored['meta'] as $perfum_key ) {
			delete_post_meta_by_key( $perfum_key );
		}
	}
	foreach ( $perfum_stored['options'] as $perfum_option ) {
		delete_option( $perfum_option );
	}

	if ( is_multisite() ) {
		restore_current_blog();
	}
}

// Once per network (the site's own options on a single site).
foreach ( $perfum_stored['site_options'] as $perfum_option ) {
	delete_site_option( $perfum_option );
}
