<?php
/**
 * The scheduled scan: one recurring WP-Cron step that only starts a scan (SPEC §9 component 16, F10).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Scan;

use Performant\UnusedMedia\Lifecycle;

/**
 * Stores the interval and runs the step. It never holds, restores, deletes or sends anything (SPEC §7).
 */
final class Schedule {

	public const OPTION = 'perfum_schedule';

	public const HOOK = 'perfum_scheduled_scan';

	private const INTERVALS = array( 'off', 'daily', 'weekly' );

	/**
	 * Planner that starts the scan.
	 *
	 * @var Planner
	 */
	private Planner $planner;

	/**
	 * Set the planner.
	 *
	 * @param Planner $planner Planner.
	 */
	public function __construct( Planner $planner ) {
		$this->planner = $planner;
	}

	/**
	 * Hook the cron step.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/**
	 * Choose the interval: replaces any event; the first run is one interval from now.
	 *
	 * @param string $interval off, daily or weekly (anything else is off).
	 */
	public function set( string $interval ): void {
		$interval = in_array( $interval, self::INTERVALS, true ) ? $interval : 'off';
		wp_clear_scheduled_hook( self::HOOK );
		$this->save( array( 'interval' => $interval ) );
		if ( 'off' !== $interval ) {
			wp_schedule_event( time() + ( 'daily' === $interval ? DAY_IN_SECONDS : WEEK_IN_SECONDS ), $interval, self::HOOK );
		}
	}

	/**
	 * The cron callback: start a scan or record why not.
	 */
	public function run(): void {
		$state = (string) $this->planner->status()['state'];
		if ( in_array( $state, array( 'running', 'cancelling' ), true ) ) {
			$result = 'running';
		} elseif ( 'failed' === $state ) {
			$result = 'failed';
		} elseif ( Lifecycle::verify() ) {
			$result = 'tables_missing';
		} else {
			$result = true === $this->planner->start() ? 'started' : 'running';
		}
		$this->save(
			array(
				'last_run'    => time(),
				'last_result' => $result,
			)
		);
	}

	/**
	 * Interval, next and last run, and whether the scheduler looks stuck.
	 *
	 * @return array{interval:string, next_run:?int, last_run:int, last_result:string, overdue:bool}
	 */
	public function status(): array {
		$stored = $this->stored();
		$next   = wp_next_scheduled( self::HOOK );
		$on     = 'off' !== $stored['interval'];
		return array(
			'interval'    => $stored['interval'],
			'next_run'    => $next ? (int) $next : null,
			'last_run'    => $stored['last_run'],
			'last_result' => $stored['last_result'],
			// DISABLE_WP_CRON alone is no signal: many hosts run a real cron instead.
			'overdue'     => $on && ( ! $next || $next < time() - HOUR_IN_SECONDS ),
		);
	}

	/**
	 * Activation: schedule again when an interval is stored and no event exists.
	 */
	public function restore(): void {
		$interval = $this->stored()['interval'];
		if ( 'off' !== $interval && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + ( 'daily' === $interval ? DAY_IN_SECONDS : WEEK_IN_SECONDS ), $interval, self::HOOK );
		}
	}

	/**
	 * Deactivation: remove the event, keep the option.
	 */
	public function clear(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Merge fields into the stored option (autoload off).
	 *
	 * @param array<string,mixed> $fields Fields to change.
	 */
	private function save( array $fields ): void {
		update_option( self::OPTION, array_merge( $this->stored(), $fields ), false );
	}

	/**
	 * The stored option with defaults.
	 *
	 * @return array{interval:string, last_run:int, last_result:string}
	 */
	private function stored(): array {
		$raw      = get_option( self::OPTION, array() );
		$raw      = is_array( $raw ) ? $raw : array();
		$interval = (string) ( $raw['interval'] ?? 'off' );
		return array(
			'interval'    => in_array( $interval, self::INTERVALS, true ) ? $interval : 'off',
			'last_run'    => (int) ( $raw['last_run'] ?? 0 ),
			'last_result' => (string) ( $raw['last_result'] ?? '' ),
		);
	}
}
