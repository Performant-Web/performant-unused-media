<?php
/**
 * Activation, deactivation and the database tables (SPEC §9 component 14, §14).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia;

/**
 * Creates and verifies the four tables, per site. Deactivation removes nothing.
 */
final class Lifecycle {

	const DB_VERSION = '2';

	const VERSION_OPTION = 'perfum_db_version';

	const ERROR_OPTION = 'perfum_install_error';

	const KEEP_OPTION = 'perfum_keep_data';

	const KEEP_ACTION = 'perfum_keep_data';

	const TABLES = array( 'results', 'evidence', 'deleted', 'orphans' );

	/**
	 * Activation hook: install on the current site. Other sites of a network install on their next admin load.
	 */
	public static function activate(): void {
		self::install();
		Core\Jobs::reschedule_running( 'scan' );
		Core\Jobs::reschedule_running( Orphans\Finder::JOB );
		( new Scan\Schedule( new Scan\Planner() ) )->restore();
	}

	/**
	 * Deactivation hook: stops the scheduled step; nothing is removed (SPEC §14).
	 */
	public static function deactivate(): void {
		Core\Jobs::unschedule( 'scan' );
		Core\Jobs::unschedule( Orphans\Finder::JOB );
		( new Scan\Schedule( new Scan\Planner() ) )->clear();
		if ( is_multisite() ) {
			// The network scan's queue is on the main site; its state option stays.
			Admin\NetworkScreen::unschedule();
		}
	}

	/**
	 * Hook the upgrade check.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		add_action( 'admin_post_' . self::KEEP_ACTION, array( self::class, 'save_keep_data_and_redirect' ) );
	}

	/**
	 * Whether the data stays when the plugin is deleted. Off unless the user ticked the box.
	 */
	public static function keep_data(): bool {
		return '1' === get_option( self::KEEP_OPTION );
	}

	/**
	 * Store or clear the "keep data" choice from a POST. Capability first, then the nonce.
	 *
	 * @param array<string,mixed> $post The request's POST data.
	 */
	public static function save_keep_data( array $post ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-unused-media' ), 403 );
		}
		check_admin_referer( self::KEEP_ACTION );
		if ( ! empty( $post['keep_data'] ) ) {
			update_option( self::KEEP_OPTION, '1', false );
		} else {
			delete_option( self::KEEP_OPTION );
		}
	}

	/**
	 * The admin-post handler: save, then back to our screen with a notice.
	 */
	public static function save_keep_data_and_redirect(): void {
		self::save_keep_data( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- checked in save_keep_data().
		wp_safe_redirect( add_query_arg( 'perfum_saved', '1', admin_url( 'upload.php?page=performant-unused-media' ) ) );
		exit;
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

		$wpdb->suppress_errors( true );
		dbDelta( self::schema( $wpdb->get_charset_collate() ) );
		$wpdb->suppress_errors( false );

		$missing = self::verify();
		if ( $missing ) {
			update_option( self::ERROR_OPTION, $missing, false );
			return;
		}
		delete_option( self::ERROR_OPTION );
		update_option( self::VERSION_OPTION, self::DB_VERSION, true );
	}

	/**
	 * The CREATE TABLE statements for dbDelta, in the table order of TABLES.
	 *
	 * @param string $charset The site's charset and collation clause.
	 * @return string[]
	 */
	private static function schema( string $charset ): array {
		$results = self::table( 'results' );
		$evid    = self::table( 'evidence' );
		$deleted = self::table( 'deleted' );
		$orphans = self::table( 'orphans' );
		return array(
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
			"CREATE TABLE {$orphans} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  scan_id bigint(20) unsigned NOT NULL,
  path varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  size bigint(20) unsigned NOT NULL DEFAULT 0,
  modified datetime NOT NULL,
  state varchar(12) NOT NULL,
  cause varchar(191) NOT NULL DEFAULT '',
  places text NOT NULL,
  places_count int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY state (scan_id,state,size),
  KEY path (scan_id,path(191))
) {$charset};",
		);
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
	 * The support block (SPEC F8): label => value, in order. No file names, paths, URLs or user data.
	 *
	 * @param int|null      $held    Held files when the caller already counted them (saves a query).
	 * @param string[]|null $missing Missing tables when the caller already verified them (saves a query).
	 * @return array<string,string>
	 */
	public static function diagnostics( ?int $held = null, ?array $missing = null ): array {
		$planner = new Scan\Planner();
		$last    = $planner->last();
		$missing = $missing ?? self::verify();
		$scan    = self::scan_fields( $last, $missing, $held );
		$values  = array(
			PERFUM_VERSION,
			get_bloginfo( 'version' ),
			PHP_VERSION,
			is_multisite() ? __( 'Yes', 'performant-unused-media' ) : __( 'No', 'performant-unused-media' ),
			defined( 'WC_VERSION' ) ? (string) WC_VERSION : __( 'Not active', 'performant-unused-media' ),
			self::builders_text(),
			$missing ? implode( ', ', $missing ) : 'OK',
			(string) $planner->status()['state'],
			$scan['when'],
			$scan['counts'],
			(string) Hold\Deleter::hold_days(),
			self::schedule_text(),
		);
		return array_combine( self::labels(), $values );
	}

	/**
	 * The labels of diagnostics(), in the order the block shows them.
	 *
	 * @return string[]
	 */
	private static function labels(): array {
		return array(
			__( 'Plugin version', 'performant-unused-media' ),
			__( 'WordPress version', 'performant-unused-media' ),
			__( 'PHP version', 'performant-unused-media' ),
			__( 'Multisite', 'performant-unused-media' ),
			__( 'WooCommerce', 'performant-unused-media' ),
			__( 'Page builders', 'performant-unused-media' ),
			__( 'Tables', 'performant-unused-media' ),
			__( 'Scan state', 'performant-unused-media' ),
			__( 'Last scan', 'performant-unused-media' ),
			__( 'Counts', 'performant-unused-media' ),
			__( 'Hold days', 'performant-unused-media' ),
			__( 'Scan automatically', 'performant-unused-media' ),
		);
	}

	/**
	 * The automatic scan: interval, last run and next run.
	 */
	private static function schedule_text(): string {
		$status = ( new Scan\Schedule( new Scan\Planner() ) )->status();
		$names  = array(
			'off'    => __( 'Off', 'performant-unused-media' ),
			'daily'  => __( 'Daily', 'performant-unused-media' ),
			'weekly' => __( 'Weekly', 'performant-unused-media' ),
		);
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$last   = $status['last_run'] > 0 ? (string) wp_date( $format, $status['last_run'] ) : __( 'never', 'performant-unused-media' );
		$next   = null !== $status['next_run'] ? (string) wp_date( $format, $status['next_run'] ) : __( 'none', 'performant-unused-media' );
		/* translators: 1: Off, Daily or Weekly, 2: date of the last run or "never", 3: date of the next run or "none" */
		return sprintf( __( '%1$s; last run: %2$s; next run: %3$s', 'performant-unused-media' ), $names[ $status['interval'] ], $last, $next );
	}

	/**
	 * Active page builders as "Name (tested)" or "Name (not tested)", comma-separated, or "None".
	 */
	private static function builders_text(): string {
		$classify = new Scan\Classifier( new Scan\Index(), new Results\Store() );
		$builders = (array) $classify->builders();
		foreach ( $classify->untested_builders() as $name ) {
			$builders[ $name ] = false;
		}
		$list = array();
		foreach ( $builders as $name => $tested ) {
			/* translators: 1: page builder name, 2: tested or not tested */
			$list[] = sprintf( '%1$s (%2$s)', $name, $tested ? __( 'tested', 'performant-unused-media' ) : __( 'not tested', 'performant-unused-media' ) );
		}
		return $list ? implode( ', ', $list ) : __( 'None', 'performant-unused-media' );
	}

	/**
	 * The last scan's time and counts, or "No scan yet" for both.
	 *
	 * @param array<string,mixed>|null $last    The planner's last scan summary.
	 * @param string[]                 $missing Short names of missing tables.
	 * @param int|null                 $held    Held files when the caller already counted them.
	 * @return array{when:string,counts:string}
	 */
	private static function scan_fields( ?array $last, array $missing, ?int $held ): array {
		$none = __( 'No scan yet', 'performant-unused-media' );
		if ( ! $last ) {
			return array(
				'when'   => $none,
				'counts' => $none,
			);
		}
		$when = (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $last['finished'] ?? 0 ) );
		// The scan summary holds Store::counts() from when it finished; no second query.
		$c    = (array) ( $last['counts'] ?? array() );
		$held = $held ?? ( $missing ? 0 : ( new Results\Store() )->held_count( (int) $last['id'] ) );
		return array(
			'when'   => $when,
			'counts' => sprintf(
				/* translators: 1: used, 2: unused, 3: can't tell, 4: held file counts */
				__( 'Used %1$d, Unused %2$d, Can\'t tell %3$d, Held %4$d', 'performant-unused-media' ),
				$c['used'] ?? 0,
				$c['unused'] ?? 0,
				$c['cant_tell'] ?? 0,
				$held
			),
		);
	}

	/**
	 * The block as text, one "Label: value" per line.
	 *
	 * @param int|null      $held    Held files when already counted.
	 * @param string[]|null $missing Missing tables when already verified.
	 */
	public static function diagnostics_text( ?int $held = null, ?array $missing = null ): string {
		$lines = array();
		foreach ( self::diagnostics( $held, $missing ) as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Site Health → Info section.
	 *
	 * @param mixed $info Debug information.
	 * @return mixed
	 */
	public static function debug_information( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}
		$fields = array();
		foreach ( self::diagnostics() as $label => $value ) {
			$fields[ sanitize_key( $label ) ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		$info['performant-unused-media'] = array(
			'label'  => __( 'Performant Unused Media', 'performant-unused-media' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * Everything the plugin stores, for uninstall (SPEC §9 Data).
	 *
	 * @return array{options:string[], site_options:string[], tables:string[], meta:string[]}
	 */
	public static function stored(): array {
		return array(
			'options'      => array( 'perfum_scan', 'perfum_lock_scan', 'perfum_keep_data', self::VERSION_OPTION, self::ERROR_OPTION, Scan\Schedule::OPTION, 'perfum_orphans', 'perfum_lock_orphans' ),
			'site_options' => array( Admin\NetworkScreen::OPTION ),
			'tables'       => array( 'perfum_results', 'perfum_evidence', 'perfum_deleted', 'perfum_orphans' ),
			'meta'         => array( '_perfum_held' ),
		);
	}
}
