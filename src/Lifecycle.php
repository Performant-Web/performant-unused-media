<?php
/**
 * Activation, deactivation and the database tables (SPEC §9 component 14, §14).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia;

/**
 * Creates and verifies the three tables, per site. Deactivation removes nothing.
 */
final class Lifecycle {

	const DB_VERSION = '1';

	const VERSION_OPTION = 'perfum_db_version';

	const ERROR_OPTION = 'perfum_install_error';

	const TABLES = array( 'results', 'evidence', 'deleted' );

	/**
	 * Activation hook: install on the current site. Other sites of a network install on their next admin load.
	 */
	public static function activate(): void {
		self::install();
		Core\Jobs::reschedule_running( 'scan' );
	}

	/**
	 * Deactivation hook: stops the scheduled step; nothing is removed (SPEC §14).
	 */
	public static function deactivate(): void {
		Core\Jobs::unschedule( 'scan' );
	}

	/**
	 * Hook the upgrade check.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
	}

	/**
	 * Prefixed table name for results, evidence or deleted.
	 *
	 * @param string $short Short name.
	 */
	public static function table( string $short ): string {
		global $wpdb;
		return $wpdb->prefix . 'perfum_' . $short;
	}

	/**
	 * Run install() when this site's schema is behind.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( self::VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Create or update the tables, verify them, and record a failure instead of throwing.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$results = self::table( 'results' );
		$evid    = self::table( 'evidence' );
		$deleted = self::table( 'deleted' );

		$wpdb->suppress_errors( true );
		dbDelta(
			array(
				"CREATE TABLE {$results} (
  scan_id bigint(20) unsigned NOT NULL,
  media_id bigint(20) unsigned NOT NULL,
  state varchar(10) NOT NULL,
  size bigint(20) unsigned NOT NULL DEFAULT 0,
  cause varchar(191) NOT NULL DEFAULT '',
  evidence_count int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (scan_id,media_id),
  KEY state (scan_id,state,size)
) {$charset};",
				"CREATE TABLE {$evid} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scan_id bigint(20) unsigned NOT NULL,
  media_id bigint(20) unsigned NOT NULL,
  source_type varchar(20) NOT NULL,
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  label varchar(191) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY media (scan_id,media_id)
) {$charset};",
				"CREATE TABLE {$deleted} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  media_id bigint(20) unsigned NOT NULL,
  file_name varchar(255) NOT NULL,
  size bigint(20) unsigned NOT NULL DEFAULT 0,
  held_at datetime NOT NULL,
  deleted_at datetime NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY deleted_at (deleted_at)
) {$charset};",
			)
		);
		$wpdb->suppress_errors( false );

		$missing = self::verify();
		if ( $missing ) {
			update_option( self::ERROR_OPTION, $missing, false );
			return;
		}
		delete_option( self::ERROR_OPTION );
		update_option( self::VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Short names of missing tables. One query; never call on a front-end request.
	 *
	 * @return string[]
	 */
	public static function verify(): array {
		global $wpdb;
		$found   = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table( '' ) ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$missing = array();
		foreach ( self::TABLES as $short ) {
			if ( ! in_array( self::table( $short ), $found, true ) ) {
				$missing[] = $short;
			}
		}
		return $missing;
	}

	/**
	 * Everything the plugin stores, for uninstall (SPEC §9 Data).
	 *
	 * @return array{options:string[], tables:string[], meta:string[]}
	 */
	public static function stored(): array {
		return array(
			'options' => array( 'perfum_scan', 'perfum_lock_scan', 'perfum_keep_data', self::VERSION_OPTION, self::ERROR_OPTION ),
			'tables'  => array( 'perfum_results', 'perfum_evidence', 'perfum_deleted' ),
			'meta'    => array( '_perfum_held' ),
		);
	}
}
