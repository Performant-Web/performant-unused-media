<?php
/**
 * The network scan: every subsite, one at a time (SPEC §9 component 17, F11).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Admin;

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Scan\Planner;
use Throwable;
use WP_Error;

/**
 * Runner for "Scan all sites". The state lives in one site option; each step scans one batch of one subsite
 * in that subsite's own context, using the subsite's own scan job. It never holds, restores or deletes.
 */
final class NetworkScreen {

	public const HOOK     = 'perfum_network_step';
	public const OPTION   = 'perfum_network_scan';
	public const PER_PAGE = 20;
	public const SLUG     = 'performant-unused-media-network';

	private const LOCK_SECONDS = 60;

	/**
	 * Each subsite's scan is started and read through this planner.
	 *
	 * @var Planner
	 */
	private Planner $planner;

	/**
	 * Hook suffix of our page, '' until the menu is built.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Set the planner.
	 *
	 * @param Planner $planner Scan job.
	 */
	public function __construct( Planner $planner ) {
		$this->planner = $planner;
	}

	/**
	 * Whether the network scan exists here: a multisite network with the plugin network-activated.
	 */
	public static function enabled(): bool {
		if ( ! is_multisite() ) {
			return false;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active_for_network( plugin_basename( PERFUM_FILE ) );
	}

	/**
	 * Hook the step.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'step' ) );
		add_action( 'network_admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the submenu under Network Admin → Settings.
	 */
	public function menu(): void {
		$hook       = add_submenu_page( 'settings.php', __( 'Unused Media', 'performant-unused-media' ), __( 'Unused Media', 'performant-unused-media' ), 'manage_network_options', self::SLUG, array( $this, 'render' ) );
		$this->hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Load the script on our page only.
	 *
	 * @param string $hook Current page's hook suffix.
	 */
	public function enqueue( $hook ): void {
		if ( '' === $this->hook || $hook !== $this->hook ) {
			return;
		}
		wp_enqueue_script( 'perfum-network', plugins_url( 'assets/network.js', PERFUM_FILE ), array( 'wp-api-fetch', 'wp-a11y' ), PERFUM_VERSION, true );
	}

	/**
	 * Print the page: the state line, "Scan all sites" and the table. It has no hold, restore or delete control.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-unused-media' ), 403 );
		}
		$state = self::state();
		$page  = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification -- display only.
		$table = new NetworkTable( $state );
		$table->set_page( $page );
		$table->prepare_items();

		$running = 'running' === $state['state'];
		printf(
			'<div class="wrap" id="perfum-network" data-polling="%d" data-scan-text="%s" data-done-text="%s">',
			$running ? 1 : 0,
			/* translators: 1: site number, 2: number of sites, 3: site name. */
			esc_attr__( 'Scanning site %1$d of %2$d: %3$s', 'performant-unused-media' ),
			esc_attr__( 'The network scan has finished.', 'performant-unused-media' )
		);
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Unused Media', 'performant-unused-media' ) . '</h1><hr class="wp-header-end">';
		echo '<div id="perfum-network-notice" class="notice notice-error inline" role="alert" hidden></div>';
		echo '<p id="perfum-network-state">' . esc_html( $this->state_text( $state ) ) . '</p>';
		echo '<p><button type="button" class="button button-primary" id="perfum-network-scan" data-perfum-action="/network/scan"' . ( $running ? ' disabled' : '' ) . '>' . esc_html__( 'Scan all sites', 'performant-unused-media' ) . '</button></p>';
		$table->display();
		echo '</div>';
	}

	/**
	 * The line above the button: what the network scan is doing or did.
	 *
	 * @param array<string,mixed> $state Network state.
	 */
	private function state_text( array $state ): string {
		if ( 'running' === $state['state'] ) {
			$total = count( $state['sites'] ) + count( $state['queue'] ) + ( null === $state['current'] ? 0 : 1 );
			$name  = null === $state['current'] ? '' : (string) get_blog_option( (int) $state['current'], 'blogname' );
			/* translators: 1: site number, 2: number of sites, 3: site name. */
			return sprintf( __( 'Scanning site %1$d of %2$d: %3$s', 'performant-unused-media' ), min( $total, count( $state['sites'] ) + 1 ), $total, $name );
		}
		if ( 'done' === $state['state'] ) {
			/* translators: %s: date and time. */
			return sprintf( __( 'Network scan finished on %s.', 'performant-unused-media' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['finished'] ) );
		}
		return __( "No network scan yet. Each site's own last scan is shown below.", 'performant-unused-media' );
	}

	/**
	 * The stored state, with defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		$stored = get_site_option( self::OPTION, array() );
		return array_merge(
			array(
				'state'           => 'idle',
				'started'         => 0,
				'finished'        => 0,
				'queue'           => array(),
				'current'         => null,
				'current_started' => false,
				'sites'           => array(),
				'locked_until'    => 0,
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/**
	 * Start a network scan: queue every live subsite and schedule the first step.
	 *
	 * @return array<string,mixed>|WP_Error The state.
	 */
	public function start() {
		if ( 'running' === self::state()['state'] ) {
			return new WP_Error( 'perfum_network_running', __( 'A network scan is already running.', 'performant-unused-media' ), array( 'status' => 409 ) );
		}
		$ids   = get_sites(
			array(
				'fields'   => 'ids',
				'number'   => 0,
				'deleted'  => 0,
				'archived' => 0,
				'spam'     => 0,
				'orderby'  => 'id',
				'order'    => 'ASC',
			)
		);
		$queue = array_map( 'intval', $ids );
		$state = array_merge(
			self::state(),
			array(
				'state'           => $queue ? 'running' : 'done',
				'started'         => time(),
				'finished'        => $queue ? 0 : time(),
				'queue'           => $queue,
				'current'         => null,
				'current_started' => false,
				'sites'           => array(),
				'locked_until'    => 0,
			)
		);
		update_site_option( self::OPTION, $state );
		if ( $queue ) {
			self::schedule();
		}
		return $state;
	}

	/**
	 * One step: at most one batch of one subsite.
	 */
	public function step(): void {
		$state = self::state();
		if ( 'running' !== $state['state'] || $state['locked_until'] > time() ) {
			return;
		}
		if ( null === $state['current'] ) {
			$state['current']         = array_shift( $state['queue'] );
			$state['current_started'] = false;
		}
		if ( null === $state['current'] ) {
			$this->finish( $state );
			return;
		}
		$state['locked_until'] = time() + self::LOCK_SECONDS;
		update_site_option( self::OPTION, $state );

		$id = (int) $state['current'];
		try {
			$outcome = $this->scan_batch( $id, $state['current_started'] );
		} catch ( Throwable $e ) {
			$outcome = array(
				'state' => 'failed',
				'error' => $e->getMessage(),
			);
		}
		$state['current_started'] = true;
		if ( 'running' !== $outcome['state'] ) {
			$state['sites'][ $id ] = array(
				'state'    => $outcome['state'],
				'error'    => $outcome['error'] ?? '',
				'finished' => time(),
			);
			$state['current']      = null;
		}
		$state['locked_until'] = 0;
		if ( null === $state['current'] && ! $state['queue'] ) {
			$this->finish( $state );
			return;
		}
		update_site_option( self::OPTION, $state );
		self::schedule();
	}

	/**
	 * Mark the whole scan done.
	 *
	 * @param array<string,mixed> $state State.
	 */
	private function finish( array $state ): void {
		$state['state']        = 'done';
		$state['finished']     = time();
		$state['current']      = null;
		$state['locked_until'] = 0;
		update_site_option( self::OPTION, $state );
	}

	/**
	 * Run one batch on a subsite and report where its scan stands.
	 *
	 * @param int  $id      Blog ID.
	 * @param bool $started Whether this subsite's scan was already started by the runner.
	 * @return array{state:string, error?:string} state is running, done, failed, gone or cancelled.
	 */
	private function scan_batch( int $id, bool $started ): array {
		$site = get_site( $id );
		if ( ! $site || $site->deleted ) {
			return $this->gone();
		}
		switch_to_blog( $id );
		try {
			return $this->scan_here( $started );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * The batch, with the subsite as the current site.
	 *
	 * @param bool $started Whether the runner already started this subsite's scan.
	 * @return array{state:string, error?:string}
	 */
	private function scan_here( bool $started ): array {
		$missing = Lifecycle::verify();
		if ( $missing ) {
			Lifecycle::install();
			$missing = Lifecycle::verify();
			if ( $missing ) {
				return array(
					'state' => 'failed',
					'error' => __( "The plugin's tables could not be created on this site.", 'performant-unused-media' ),
				);
			}
		}
		$planner = $this->planner;
		if ( ! $started ) {
			$job = $planner->status();
			if ( 'failed' === $job['state'] ) {
				return array(
					'state' => 'failed',
					'error' => (string) $job['error'],
				);
			}
			if ( 'running' !== $job['state'] ) {
				$begun = $planner->start();
				if ( is_wp_error( $begun ) ) {
					return array(
						'state' => 'failed',
						'error' => $begun->get_error_message(),
					);
				}
			}
		}
		Jobs::run_step( Planner::JOB );
		$job = $planner->status();
		switch ( $job['state'] ) {
			case 'done':
				return array( 'state' => 'done' );
			case 'failed':
				return array(
					'state' => 'failed',
					'error' => (string) $job['error'],
				);
			case 'cancelled':
				return array( 'state' => 'cancelled' );
		}
		return array( 'state' => 'running' );
	}

	/**
	 * Outcome for a subsite that was deleted during the scan.
	 *
	 * @return array{state:string, error:string}
	 */
	private function gone(): array {
		return array(
			'state' => 'gone',
			'error' => __( 'This site was deleted during the network scan.', 'performant-unused-media' ),
		);
	}

	/**
	 * Queue the next step in the main site's context, the way Core\Jobs queues one.
	 */
	public static function schedule(): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array(), Jobs::GROUP );
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * Remove a queued step (network deactivation).
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), Jobs::GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * The GET /network/status body.
	 *
	 * @param int $page Page, from 1.
	 * @return array<string,mixed>
	 */
	public function status( int $page ): array {
		$state = self::state();
		$ids   = get_sites(
			array(
				'fields'   => 'ids',
				'number'   => 0,
				'deleted'  => 0,
				'archived' => 0,
				'spam'     => 0,
				'orderby'  => 'id',
				'order'    => 'ASC',
			)
		);
		$total = count( $ids );
		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$rows  = array();
		foreach ( array_slice( array_map( 'intval', $ids ), ( max( 1, $page ) - 1 ) * self::PER_PAGE, self::PER_PAGE ) as $id ) {
			$rows[] = $this->row( $id, $state );
		}
		$current = null;
		if ( null !== $state['current'] ) {
			$current = array(
				'id'   => (int) $state['current'],
				'name' => (string) get_blog_option( (int) $state['current'], 'blogname' ),
			);
		}
		return array(
			'state'    => $state['state'],
			'started'  => (int) $state['started'],
			'finished' => (int) $state['finished'],
			'total'    => count( $state['sites'] ) + count( $state['queue'] ) + ( null === $state['current'] ? 0 : 1 ),
			'done'     => count( $state['sites'] ),
			'current'  => $current,
			'sites'    => $rows,
			'page'     => $page,
			'pages'    => $pages,
		);
	}

	/**
	 * One site's row.
	 *
	 * @param int                 $id    Blog ID.
	 * @param array<string,mixed> $state Network state.
	 * @return array<string,mixed>
	 */
	private function row( int $id, array $state ): array {
		$row = array(
			'id'        => $id,
			'name'      => (string) get_blog_option( $id, 'blogname' ),
			'url'       => get_admin_url( $id, 'upload.php?page=performant-unused-media' ),
			'state'     => 'not_scanned',
			'error'     => '',
			'progress'  => null,
			'last_scan' => null,
		);
		if ( isset( $state['sites'][ $id ] ) ) {
			$row['state'] = $state['sites'][ $id ]['state'];
			$row['error'] = $state['sites'][ $id ]['error'];
		} elseif ( (int) $state['current'] === $id && 'running' === $state['state'] ) {
			$row['state'] = 'scanning';
		} elseif ( in_array( $id, array_map( 'intval', $state['queue'] ), true ) ) {
			$row['state'] = 'queued';
		}
		switch_to_blog( $id );
		try {
			$planner = $this->planner;
			if ( 'scanning' === $row['state'] ) {
				$row['progress'] = $planner->status();
			}
			$last = $planner->last();
			if ( $last ) {
				$row['last_scan'] = array(
					'finished' => (int) ( $last['finished'] ?? 0 ),
					'counts'   => $last['counts'] ?? array(),
				);
			}
		} finally {
			restore_current_blog();
		}
		return $row;
	}
}
