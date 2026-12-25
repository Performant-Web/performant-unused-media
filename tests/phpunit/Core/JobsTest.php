<?php
/**
 * Tests for the job runner.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests\Core;

use Performant\UnusedMedia\Core\Jobs;
use WP_UnitTestCase;

/**
 * Covers Core\Jobs with a job over the integers 1-120, 50 per call.
 */
class JobsTest extends WP_UnitTestCase {

	/**
	 * Items handled, in order.
	 *
	 * @var int[]
	 */
	private array $handled = array();

	/**
	 * Callback calls.
	 *
	 * @var int
	 */
	private int $calls = 0;

	/**
	 * Throw after this item (0 = never).
	 *
	 * @var int
	 */
	private int $throw_after = 0;

	/**
	 * Runs inside the batch, before it works (a cancel arriving mid-step), or null.
	 *
	 * @var callable|null
	 */
	private $during = null;

	public function set_up(): void {
		parent::set_up();
		$this->handled     = array();
		$this->calls       = 0;
		$this->throw_after = 0;
		$this->during      = null;
		delete_option( 'perfum_test' );
		delete_option( 'perfum_lock_test' );
		Jobs::unschedule( 'test' );
		$this->register( 5 );
	}

	private function register( int $time_limit ): void {
		Jobs::register(
			'test',
			array(
				'time_limit' => $time_limit,
				'callback'   => function ( $cursor, $args, $deadline ) {
					++$this->calls;
					if ( null !== $this->during ) {
						( $this->during )();
					}
					$i = (int) $cursor;
					$n = 0;
					while ( $i < 120 && $n < 50 && microtime( true ) < $deadline ) {
						++$i;
						++$n;
						$this->handled[] = $i;
						if ( $this->throw_after === $i ) {
							throw new \RuntimeException( 'boom' );
						}
					}
					return array(
						'cursor'   => $i,
						'done'     => $n,
						'total'    => 120,
						'finished' => 120 === $i,
					);
				},
			)
		);
	}

	private function pending(): int {
		return count( _get_cron_array() ? array_filter( _get_cron_array(), fn( $e ) => isset( $e[ Jobs::HOOK ] ) ) : array() );
	}

	public function test_start_schedules_one_event_and_does_not_run(): void {
		$this->assertTrue( Jobs::start( 'test' ) );
		$this->assertSame( 'running', Jobs::status( 'test' )['state'] );
		$this->assertSame( 0, $this->calls );
		$this->assertNotFalse( wp_next_scheduled( Jobs::HOOK, array( 'test' ) ) );
		$this->assertSame( 1, $this->pending() );
	}

	public function test_three_steps_finish(): void {
		Jobs::start( 'test' );
		Jobs::run_step( 'test' );
		$s = Jobs::status( 'test' );
		$this->assertSame( 50, $s['cursor'] );
		$this->assertSame( range( 1, 50 ), $this->handled );
		$this->assertNotFalse( wp_next_scheduled( Jobs::HOOK, array( 'test' ) ) );
		Jobs::run_step( 'test' );
		Jobs::run_step( 'test' );
		$s = Jobs::status( 'test' );
		$this->assertSame( 120, $s['done'] );
		$this->assertSame( 'done', $s['state'] );
	}

	public function test_deadline_stops_the_batch_early(): void {
		$this->register( 0 );
		Jobs::start( 'test' );
		Jobs::run_step( 'test' );
		$this->assertLessThan( 50, count( $this->handled ) );
		$this->assertSame( 'running', Jobs::status( 'test' )['state'] );
	}

	public function test_failure_keeps_cursor_and_resume_continues(): void {
		Jobs::start( 'test' );
		Jobs::run_step( 'test' );
		$this->throw_after = 53;
		Jobs::run_step( 'test' );
		$s = Jobs::status( 'test' );
		$this->assertSame( 'failed', $s['state'] );
		$this->assertSame( 'boom', $s['error'] );
		$this->assertSame( 50, $s['cursor'] );

		$this->throw_after = 0;
		$this->handled     = array();
		$this->assertTrue( Jobs::resume( 'test' ) );
		Jobs::run_step( 'test' );
		$this->assertSame( range( 51, 100 ), $this->handled );
	}

	public function test_cancel(): void {
		Jobs::start( 'test' );
		$this->assertTrue( Jobs::cancel( 'test' ) );
		Jobs::run_step( 'test' );
		$this->assertSame( 'cancelled', Jobs::status( 'test' )['state'] );
		$this->assertSame( 0, $this->calls );
		$this->assertFalse( Jobs::resume( 'test' ) );
		$this->assertFalse( Jobs::cancel( 'test' ) );
	}

	public function test_cancel_during_a_batch_stops_after_that_batch(): void {
		Jobs::start( 'test' );
		// The first step start() queued is not what these tests are about.
		Jobs::unschedule( 'test' );
		$this->during = fn() => Jobs::cancel( 'test' );
		Jobs::run_step( 'test' );
		$s            = Jobs::status( 'test' );
		$this->assertSame( 'cancelled', $s['state'] );
		$this->assertSame( 50, $s['cursor'] );
		$this->assertSame( 50, $s['done'] );
		$this->assertFalse( wp_next_scheduled( Jobs::HOOK, array( 'test' ) ) );
	}

	public function test_cancel_then_throw_is_cancelled_not_failed(): void {
		Jobs::start( 'test' );
		// The first step start() queued is not what these tests are about.
		Jobs::unschedule( 'test' );
		$this->during      = fn() => Jobs::cancel( 'test' );
		$this->throw_after = 10;
		Jobs::run_step( 'test' );
		$s = Jobs::status( 'test' );
		$this->assertSame( 'cancelled', $s['state'] );
		$this->assertSame( '', $s['error'] );
		$this->assertNull( $s['cursor'] );
		$this->assertFalse( wp_next_scheduled( Jobs::HOOK, array( 'test' ) ) );
	}

	public function test_cancel_written_by_another_request_is_honoured(): void {
		Jobs::start( 'test' );
		// The first step start() queued is not what these tests are about.
		Jobs::unschedule( 'test' );
		$this->during = function () {
			global $wpdb;
			// This request's option cache still holds the state read before the batch.
			$state          = get_option( 'perfum_test' );
			$state['state'] = 'cancelling';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Another request's write, bypassing this request's cache.
			$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $state ) ), array( 'option_name' => 'perfum_test' ) );
		};
		Jobs::run_step( 'test' );
		$this->assertSame( 'cancelled', Jobs::status( 'test' )['state'] );
		$this->assertFalse( wp_next_scheduled( Jobs::HOOK, array( 'test' ) ) );
	}

	public function test_unschedule_removes_a_scheduled_step(): void {
		Jobs::start( 'test' );
		$this->assertNotFalse( wp_next_scheduled( Jobs::HOOK, array( 'test' ) ) );
		Jobs::unschedule( 'test' );
		$this->assertFalse( wp_next_scheduled( Jobs::HOOK, array( 'test' ) ) );
	}

	public function test_reschedule_running_schedules_only_a_running_job(): void {
		Jobs::reschedule_running( 'test' );
		$this->assertFalse( wp_next_scheduled( Jobs::HOOK, array( 'test' ) ) );

		Jobs::start( 'test' );
		Jobs::unschedule( 'test' );
		Jobs::reschedule_running( 'test' );
		$this->assertNotFalse( wp_next_scheduled( Jobs::HOOK, array( 'test' ) ) );

		Jobs::unschedule( 'test' );
		Jobs::cancel( 'test' );
		Jobs::reschedule_running( 'test' );
		$this->assertFalse( wp_next_scheduled( Jobs::HOOK, array( 'test' ) ) );
	}

	public function test_second_start_is_refused(): void {
		Jobs::start( 'test' );
		$r = Jobs::start( 'test' );
		$this->assertWPError( $r );
		$this->assertSame( 'perfum_job_running', $r->get_error_code() );
	}

	public function test_lock_held_and_expired(): void {
		Jobs::start( 'test' );
		add_option( 'perfum_lock_test', time() + 100, '', false );
		Jobs::run_step( 'test' );
		$this->assertSame( 0, $this->calls );

		update_option( 'perfum_lock_test', time() - 1, false );
		Jobs::run_step( 'test' );
		$this->assertSame( 1, $this->calls );
		$this->assertFalse( get_option( 'perfum_lock_test' ) );
	}

	public function test_data_survives_start(): void {
		Jobs::set_data( 'test', array( 'last' => 7 ) );
		Jobs::start( 'test' );
		$this->assertSame( array( 'last' => 7 ), Jobs::data( 'test' ) );
	}

	public function test_option_is_not_autoloaded(): void {
		Jobs::start( 'test' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reading the autoload flag in a test.
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perfum_test' ) );
		$this->assertContains( $autoload, array( 'off', 'no' ) );
	}
}
