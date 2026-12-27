<?php
/**
 * Scan\Schedule: the scheduled scan step.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Scan\Schedule;
use Performant\UnusedMedia\Tests\Fixtures\ScanCase;

require_once __DIR__ . '/Fixtures/ScanCase.php';

/**
 * Interval, event, run() outcomes and the overdue signal.
 */
class ScheduleTest extends ScanCase {

	private function schedule(): Schedule {
		return new Schedule( $this->planner() );
	}

	public function set_up() {
		parent::set_up();
		delete_option( 'perfum_schedule' );
		wp_clear_scheduled_hook( 'perfum_scheduled_scan' );
	}

	public function tear_down() {
		wp_clear_scheduled_hook( 'perfum_scheduled_scan' );
		delete_option( 'perfum_schedule' );
		parent::tear_down();
	}

	public function test_off_by_default() {
		$status = $this->schedule()->status();
		$this->assertSame( 'off', $status['interval'] );
		$this->assertFalse( get_option( 'perfum_schedule' ) );
		$this->assertFalse( wp_next_scheduled( 'perfum_scheduled_scan' ) );
		$this->assertFalse( $status['overdue'] );
	}

	public function test_set_schedules_replaces_and_removes_the_event() {
		$schedule = $this->schedule();
		$schedule->set( 'weekly' );
		$this->assertSame( 'weekly', wp_get_scheduled_event( 'perfum_scheduled_scan' )->schedule );
		$schedule->set( 'daily' );
		$this->assertSame( 'daily', wp_get_scheduled_event( 'perfum_scheduled_scan' )->schedule );
		$this->assertSame( 'daily', $schedule->status()['interval'] );
		$schedule->set( 'off' );
		$this->assertFalse( wp_next_scheduled( 'perfum_scheduled_scan' ) );
		$this->assertSame( 'off', $schedule->status()['interval'] );
		$this->assertFalse( wp_load_alloptions()['perfum_schedule'] ?? false );
	}

	public function test_run_starts_a_scan() {
		$schedule = $this->schedule();
		$schedule->set( 'daily' );
		$schedule->run();
		$this->assertSame( 'running', Jobs::status( 'scan' )['state'] );
		$status = $schedule->status();
		$this->assertSame( 'started', $status['last_result'] );
		$this->assertGreaterThan( 0, $status['last_run'] );
		$this->assertSame( 'daily', $status['interval'] );
	}

	public function test_run_does_not_start_while_running() {
		$schedule = $this->schedule();
		$this->planner()->start();
		$schedule->run();
		$this->assertSame( 'running', $schedule->status()['last_result'] );
	}

	public function test_run_does_not_start_after_a_failure() {
		$schedule = $this->schedule();
		$this->planner()->start();
		$state          = get_option( 'perfum_scan' );
		$state['state'] = 'failed';
		update_option( 'perfum_scan', $state );
		$schedule->run();
		$this->assertSame( 'failed', $schedule->status()['last_result'] );
		$this->assertSame( 'failed', Jobs::status( 'scan' )['state'] );
	}

	public function test_run_records_missing_tables() {
		$schedule = $this->schedule();
		$hide     = static fn( $q ) => 0 === strpos( $q, 'SHOW TABLES' ) ? "SHOW TABLES LIKE 'perfum_no_such'" : $q;
		add_filter( 'query', $hide );
		$schedule->run();
		remove_filter( 'query', $hide );
		$this->assertSame( 'tables_missing', $schedule->status()['last_result'] );
		$this->assertNotSame( 'running', Jobs::status( 'scan' )['state'] );
	}

	public function test_overdue() {
		$schedule = $this->schedule();
		$schedule->set( 'daily' );
		$this->assertFalse( $schedule->status()['overdue'] );
		wp_clear_scheduled_hook( 'perfum_scheduled_scan' );
		wp_schedule_event( time() - HOUR_IN_SECONDS - 60, 'daily', 'perfum_scheduled_scan' );
		$this->assertTrue( $schedule->status()['overdue'] );
		wp_clear_scheduled_hook( 'perfum_scheduled_scan' );
		wp_schedule_event( time() - HOUR_IN_SECONDS + 600, 'daily', 'perfum_scheduled_scan' );
		$this->assertFalse( $schedule->status()['overdue'] );
		wp_clear_scheduled_hook( 'perfum_scheduled_scan' );
		$this->assertTrue( $schedule->status()['overdue'], 'Interval set but no event.' );
	}

	public function test_clear_keeps_the_option_and_restore_puts_the_event_back() {
		$schedule = $this->schedule();
		$schedule->set( 'weekly' );
		$schedule->clear();
		$this->assertFalse( wp_next_scheduled( 'perfum_scheduled_scan' ) );
		$this->assertSame( 'weekly', get_option( 'perfum_schedule' )['interval'] );
		$schedule->restore();
		$this->assertSame( 'weekly', wp_get_scheduled_event( 'perfum_scheduled_scan' )->schedule );
	}

	public function test_restore_does_nothing_when_off() {
		$this->schedule()->restore();
		$this->assertFalse( wp_next_scheduled( 'perfum_scheduled_scan' ) );
	}

	public function test_run_makes_at_most_five_queries() {
		global $wpdb;
		$schedule = $this->schedule();
		$schedule->set( 'daily' );
		$schedule->status();
		Jobs::status( 'scan' ); // Warm the option cache, as any request that read the scan before run() would.
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		}
		$wpdb->queries = array();
		$schedule->run();
		$this->assertLessThanOrEqual( 5, count( $wpdb->queries ), print_r( array_column( $wpdb->queries, 0 ), true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}
}
