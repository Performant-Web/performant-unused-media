<?php
/**
 * Scan\Planner: the scan job.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Tests\Fixtures\TestPhase;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/TestPhase.php';

/**
 * Drives the scan one step at a time with Jobs::run_step().
 */
class PlannerTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( Lifecycle::verify() ) {
			Lifecycle::install();
		}
		$this->empty_tables();
		delete_option( 'perfum_scan' );
		delete_option( 'perfum_lock_scan' );
		Jobs::unschedule( 'scan' );
		TestPhase::$unreadable = 25;
	}

	public function tear_down() {
		Jobs::unschedule( 'scan' );
		delete_option( 'perfum_scan' );
		$this->empty_tables();
		parent::tear_down();
	}

	/**
	 * DELETE, not DROP: DDL would commit the test's transaction and leak attachments.
	 */
	private function empty_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $short ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $short ) ); // phpcs:ignore WordPress.DB
		}
	}

	private function planner( ?array $map = array(), int $time_limit = 5 ): Planner {
		$planner = new Planner( $map );
		$planner->register( $time_limit );
		return $planner;
	}

	private function attachments( int $n ): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'attachment'" ); // phpcs:ignore WordPress.DB
		for ( $i = 0; $i < $n; $i++ ) {
			self::factory()->attachment->create();
		}
		$this->assertSame( $n, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ) ); // phpcs:ignore WordPress.DB
	}

	private function steps_until_not_running( int $max = 100 ): int {
		$steps = 0;
		while ( $steps < $max && 'running' === Jobs::status( 'scan' )['state'] ) {
			Jobs::run_step( 'scan' );
			++$steps;
		}
		return $steps;
	}

	private function count_rows( string $short, int $scan_id = 0 ): int {
		global $wpdb;
		$where = $scan_id ? $wpdb->prepare( ' WHERE scan_id = %d', $scan_id ) : '';
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table( $short ) . $where ); // phpcs:ignore WordPress.DB
	}

	public function test_start_is_cheap_and_a_second_start_is_refused() {
		global $wpdb;
		$this->attachments( 3 );
		$planner = $this->planner();
		$before  = $wpdb->num_queries;
		$this->assertTrue( $planner->start() );
		$this->assertLessThanOrEqual( 5, $wpdb->num_queries - $before );
		$this->assertSame( 0, $this->count_rows( 'results' ) );
		$again = $planner->start();
		$this->assertWPError( $again );
		$this->assertSame( 'perfum_job_running', $again->get_error_code() );
	}

	public function test_index_runs_in_batches_of_500_in_order() {
		$this->attachments( 1200 );
		$planner = $this->planner();
		$planner->start();
		Jobs::run_step( 'scan' ); // Purge.
		$this->assertSame( 'index', $planner->status()['phase'] );
		$seen = array();
		foreach ( array( 500, 1000, 1200 ) as $expected ) {
			Jobs::run_step( 'scan' );
			$seen[] = $this->count_rows( 'results' );
			$this->assertSame( $expected, end( $seen ) );
		}
		$this->assertSame( 1200, $this->count_rows( 'results', 1 ) );
		global $wpdb;
		$this->assertSame( 1200, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table( 'results' ) . " WHERE state = 'cant_tell' AND cause = 'incomplete'" ) ); // phpcs:ignore WordPress.DB
	}

	public function test_scan_with_no_sources_finishes() {
		$this->attachments( 4 );
		$planner = $this->planner();
		$planner->start();
		$this->steps_until_not_running();
		$status = $planner->status();
		$this->assertSame( 'done', $status['state'] );
		$last = $planner->last();
		$this->assertSame( 1, $last['id'] );
		$this->assertGreaterThan( 0, $last['finished'] );
		$this->assertSame( 4, $last['counts']['all'] );
		$this->assertSame( array(), $last['sources'] );
	}

	public function test_fixture_phase_writes_evidence_and_caps_unreadable() {
		$this->attachments( 5 );
		$planner = $this->planner( array( 'test' => TestPhase::class ) );
		$planner->start();
		$this->steps_until_not_running();
		$this->assertSame( 'done', $planner->status()['state'] );
		$last = $planner->last();
		$this->assertSame( array( 'test' ), $last['sources'] );
		$this->assertCount( 20, $last['unreadable'] );
		$this->assertSame( 25, $last['unreadable_count'] );
		$this->assertSame( array( 'test' ), $last['builders'] );
		$this->assertSame( 5, $this->count_rows( 'evidence', 1 ) );
	}

	public function test_failed_step_resumes_without_duplicates() {
		$this->attachments( 700 );
		$planner = $this->planner( array( 'test' => TestPhase::class ) );
		$planner->start();
		Jobs::run_step( 'scan' ); // Purge.
		Jobs::run_step( 'scan' ); // Index, first 500.
		$block = static function ( $query ) {
			return false !== strpos( $query, 'INSERT IGNORE' ) ? 'INSERT INTO perfum_no_such_table VALUES (1)' : $query;
		};
		add_filter( 'query', $block );
		global $wpdb;
		$wpdb->suppress_errors( true );
		Jobs::run_step( 'scan' );
		$wpdb->suppress_errors( false );
		remove_filter( 'query', $block );
		$status = $planner->status();
		$this->assertSame( 'failed', $status['state'] );
		$this->assertNotSame( '', $status['error'] );
		$this->assertTrue( $planner->resume() );
		$this->steps_until_not_running();
		$this->assertSame( 'done', $planner->status()['state'] );
		$this->assertSame( 700, $this->count_rows( 'results', 1 ) );
		$this->assertSame( 700, $this->count_rows( 'evidence', 1 ) );
	}

	public function test_cancel_keeps_the_previous_scan_and_next_scan_purges_the_rest() {
		$this->attachments( 1200 );
		$planner = $this->planner();
		$planner->start();
		$this->steps_until_not_running();
		$first = $planner->last();
		$this->assertSame( 1200, $this->count_rows( 'results', 1 ) );

		$planner->start();
		Jobs::run_step( 'scan' ); // Purge.
		Jobs::run_step( 'scan' ); // Index, 500 rows of scan 2.
		$this->assertTrue( $planner->cancel() );
		Jobs::run_step( 'scan' );
		$this->assertSame( 'cancelled', $planner->status()['state'] );
		$this->assertSame( $first, $planner->last() );
		$this->assertSame( 1200, $this->count_rows( 'results', 1 ) );
		$this->assertSame( 500, $this->count_rows( 'results', 2 ) );

		$planner->start();
		Jobs::run_step( 'scan' ); // Purge removes the cancelled rows.
		$this->assertSame( 0, $this->count_rows( 'results', 2 ) );
		$this->assertSame( 1200, $this->count_rows( 'results', 1 ) );
	}

	public function test_only_the_last_scan_remains() {
		$this->attachments( 6 );
		$planner = $this->planner( array( 'test' => TestPhase::class ) );
		$planner->start();
		$this->steps_until_not_running();
		$planner->start();
		$this->steps_until_not_running();
		$this->assertSame( 2, $planner->last()['id'] );
		$this->assertSame( 0, $this->count_rows( 'results', 1 ) );
		$this->assertSame( 0, $this->count_rows( 'evidence', 1 ) );
		$this->assertSame( 6, $this->count_rows( 'results' ) );
		$this->assertSame( 6, $this->count_rows( 'evidence' ) );
	}

	public function test_deactivate_and_activate_handle_the_scheduled_step() {
		$this->attachments( 2 );
		$planner = $this->planner();
		$planner->start();
		$this->assertNotFalse( wp_next_scheduled( Jobs::HOOK, array( 'scan' ) ) );
		Lifecycle::deactivate();
		$this->assertFalse( wp_next_scheduled( Jobs::HOOK, array( 'scan' ) ) );
		Lifecycle::activate();
		$this->assertNotFalse( wp_next_scheduled( Jobs::HOOK, array( 'scan' ) ) );
	}

	public function test_a_phase_stops_at_its_deadline_and_continues() {
		$this->attachments( 5 );
		$planner = $this->planner( array( 'test' => TestPhase::class ), 0 );
		$planner->start();
		Jobs::run_step( 'scan' ); // Purge.
		Jobs::run_step( 'scan' ); // Index.
		$this->assertSame( 'test', $planner->status()['phase'] );
		Jobs::run_step( 'scan' );
		$status = $planner->status();
		$this->assertSame( 'test', $status['phase'] );
		$this->assertSame( 1, $status['done'] );
		$this->steps_until_not_running();
		$this->assertSame( 'done', $planner->status()['state'] );
		$this->assertSame( 5, $this->count_rows( 'evidence', 1 ) );
	}
}
