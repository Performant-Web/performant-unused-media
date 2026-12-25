<?php
/**
 * The batched, resumable, time-limited job runner (CORE C5).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Core;

use Throwable;
use WP_Error;

/**
 * One option per job holds its state; each step runs one batch under a lock, then schedules the next.
 * No request ever runs more than one batch (SPEC §10), and nothing runs inline from start().
 */
final class Jobs {

	public const HOOK  = 'perfum_job_step';
	public const GROUP = 'perfum';

	private const DEFAULT_TIME_LIMIT = 5;

	/**
	 * Registered jobs: name => array( time_limit, callback ).
	 *
	 * @var array<string, array{time_limit:int, callback:callable}>
	 */
	private static array $jobs = array();

	/**
	 * Register a job.
	 *
	 * @param string                                    $name Job name.
	 * @param array{time_limit?:int, callback:callable} $def  Seconds per step (default 5) and the batch callback.
	 */
	public static function register( string $name, array $def ): void {
		self::$jobs[ $name ] = array(
			'time_limit' => isset( $def['time_limit'] ) ? (int) $def['time_limit'] : self::DEFAULT_TIME_LIMIT,
			'callback'   => $def['callback'],
		);
	}

	/**
	 * Start a job and schedule its first step.
	 *
	 * @param string              $name Job name.
	 * @param array<string,mixed> $args Arguments passed to every step.
	 * @return true|WP_Error
	 */
	public static function start( string $name, array $args = array() ) {
		$state = self::load( $name );
		if ( in_array( $state['state'], array( 'running', 'cancelling' ), true ) ) {
			return new WP_Error( 'perfum_job_running', __( 'This job is already running.', 'performant-unused-media' ) );
		}
		$now   = time();
		$state = array_merge(
			$state,
			array(
				'state'   => 'running',
				'cursor'  => null,
				'done'    => 0,
				'total'   => 0,
				'error'   => '',
				'started' => $now,
				'updated' => $now,
				'args'    => $args,
			)
		);
		self::save( $name, $state );
		self::schedule( $name );
		return true;
	}

	/**
	 * Current status of a job.
	 *
	 * @param string $name Job name.
	 * @return array{state:string, cursor:mixed, done:int, total:int, started:int, updated:int, error:string, data:array<mixed>}
	 */
	public static function status( string $name ): array {
		$state = self::load( $name );
		unset( $state['args'] );
		return $state;
	}

	/**
	 * Ask a running job to stop at its next step.
	 *
	 * @param string $name Job name.
	 */
	public static function cancel( string $name ): bool {
		$state = self::load( $name );
		if ( 'running' !== $state['state'] ) {
			return false;
		}
		$state['state'] = 'cancelling';
		self::save( $name, $state );
		return true;
	}

	/**
	 * Continue a failed job from its last good cursor.
	 *
	 * @param string $name Job name.
	 */
	public static function resume( string $name ): bool {
		$state = self::load( $name );
		if ( 'failed' !== $state['state'] ) {
			return false;
		}
		$state['state'] = 'running';
		$state['error'] = '';
		self::save( $name, $state );
		self::schedule( $name );
		return true;
	}

	/**
	 * Run one batch. Hooked to perfum_job_step by the code that registers a product job.
	 *
	 * @param string $name Job name.
	 */
	public static function run_step( string $name ): void {
		if ( ! isset( self::$jobs[ $name ] ) || ! self::lock( $name ) ) {
			return;
		}
		try {
			self::step( $name );
		} finally {
			delete_option( self::lock_key( $name ) );
		}
	}

	/**
	 * Free data the job owner keeps across runs.
	 *
	 * @param string $name Job name.
	 * @return array<mixed>
	 */
	public static function data( string $name ): array {
		return self::load( $name )['data'];
	}

	/**
	 * Store the job owner's data. start() does not reset it.
	 *
	 * @param string       $name Job name.
	 * @param array<mixed> $data Data.
	 */
	public static function set_data( string $name, array $data ): void {
		$state         = self::load( $name );
		$state['data'] = $data;
		self::save( $name, $state );
	}

	/**
	 * Remove any scheduled step (deactivation).
	 *
	 * @param string $name Job name.
	 */
	public static function unschedule( string $name ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array( $name ), self::GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK, array( $name ) );
	}

	/**
	 * Schedule a step again for a job left running (activation).
	 *
	 * @param string $name Job name.
	 */
	public static function reschedule_running( string $name ): void {
		if ( 'running' === self::load( $name )['state'] ) {
			self::schedule( $name );
		}
	}

	/**
	 * The work of one step, with the lock held.
	 *
	 * @param string $name Job name.
	 */
	private static function step( string $name ): void {
		$state = self::load( $name );
		if ( 'cancelling' === $state['state'] ) {
			$state['state'] = 'cancelled';
			self::save( $name, $state );
			return;
		}
		if ( 'running' !== $state['state'] ) {
			return;
		}
		$job = self::$jobs[ $name ];
		try {
			$result = call_user_func(
				$job['callback'],
				$state['cursor'],
				$state['args'],
				microtime( true ) + $job['time_limit'],
				$state['data']
			);
		} catch ( Throwable $e ) {
			self::stop_after_error( $name, $state, $e->getMessage() );
			return;
		}
		$finished        = ! empty( $result['finished'] );
		$state['cursor'] = $result['cursor'] ?? $state['cursor'];
		$state['done']  += (int) ( $result['done'] ?? 0 );
		$state['total']  = (int) ( $result['total'] ?? $state['total'] );
		$state['data']   = $result['data'] ?? $state['data'];
		if ( self::cancel_requested( $name ) ) {
			// Keep the batch that finished; the owner asked to stop, so nothing more is scheduled.
			$state['state'] = 'cancelled';
			self::save( $name, $state );
			return;
		}
		$state['state'] = $finished ? 'done' : 'running';
		self::save( $name, $state );
		if ( ! $finished ) {
			self::schedule( $name );
		}
	}

	/**
	 * A batch threw: a cancel that arrived during it wins over the failure.
	 *
	 * @param string              $name    Job name.
	 * @param array<string,mixed> $state   State as it was before the batch.
	 * @param string              $message The exception's message.
	 */
	private static function stop_after_error( string $name, array $state, string $message ): void {
		if ( self::cancel_requested( $name ) ) {
			// A failed state would offer "Resume" for a scan the owner cancelled.
			$state['state'] = 'cancelled';
		} else {
			$state['state'] = 'failed';
			$state['error'] = $message;
		}
		self::save( $name, $state );
	}

	/**
	 * Whether a cancel was stored while the batch ran. Reads the database, not this request's
	 * option cache: another request may have written the cancel after this one loaded the state.
	 *
	 * @param string $name Job name.
	 */
	private static function cancel_requested( string $name ): bool {
		wp_cache_delete( 'perfum_' . $name, 'options' );
		return 'cancelling' === self::load( $name )['state'];
	}

	/**
	 * Take the lock: an atomic add_option; an expired lock is taken over.
	 *
	 * @param string $name Job name.
	 */
	private static function lock( string $name ): bool {
		$key     = self::lock_key( $name );
		$expires = time() + self::$jobs[ $name ]['time_limit'] + 10;
		if ( add_option( $key, $expires, '', false ) ) {
			return true;
		}
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( (int) get_option( $key ) >= time() ) {
			return false;
		}
		delete_option( $key );
		return add_option( $key, $expires, '', false );
	}

	/**
	 * Queue one step: Action Scheduler when present, WP-Cron otherwise.
	 *
	 * @param string $name Job name.
	 */
	private static function schedule( string $name ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( $name ), self::GROUP );
			return;
		}
		wp_schedule_single_event( time(), self::HOOK, array( $name ) );
	}

	/**
	 * Option name of a job's lock.
	 *
	 * @param string $name Job name.
	 */
	private static function lock_key( string $name ): string {
		return 'perfum_lock_' . $name;
	}

	/**
	 * Read a job's state, with defaults.
	 *
	 * @param string $name Job name.
	 * @return array{state:string, cursor:mixed, done:int, total:int, started:int, updated:int, error:string, data:array<mixed>, args:array<mixed>}
	 */
	private static function load( string $name ): array {
		$stored = get_option( 'perfum_' . $name, array() );
		return array_merge(
			array(
				'state'   => 'idle',
				'cursor'  => null,
				'done'    => 0,
				'total'   => 0,
				'started' => 0,
				'updated' => 0,
				'error'   => '',
				'data'    => array(),
				'args'    => array(),
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/**
	 * Save a job's state (autoload off).
	 *
	 * @param string              $name  Job name.
	 * @param array<string,mixed> $state State.
	 */
	private static function save( string $name, array $state ): void {
		$state['updated'] = time();
		update_option( 'perfum_' . $name, $state, false );
	}
}
