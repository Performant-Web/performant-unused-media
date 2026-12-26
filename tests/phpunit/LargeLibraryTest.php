<?php
/**
 * A large library: 20,000 media and 5,000 posts stay within the SPEC §10 budgets (F1, F7, P5).
 *
 * Run in the dev stack: vendor/bin/phpunit --group large (phpunit.xml.dist leaves the group out).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Admin\Screen;
use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Tests\Fixtures\LargeLibrary;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/LargeLibrary.php';

/**
 * Builds the library, then runs the whole scan one step at a time.
 *
 * @group large
 */
class LargeLibraryTest extends WP_UnitTestCase {

	/** Most items one step may handle, by phase (SPEC §10: 100 posts or 500 media). */
	private const STEP_ITEMS = array(
		'content' => 100,
		'meta'    => 100,
		'options' => 200,
	);

	/**
	 * The fixture.
	 *
	 * @var LargeLibrary
	 */
	private LargeLibrary $library;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( Lifecycle::verify() ) {
			Lifecycle::install();
		}
		global $wpdb;
		foreach ( Lifecycle::TABLES as $short ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $short ) ); // phpcs:ignore WordPress.DB
		}
		delete_option( 'perfum_scan' );
		delete_option( 'perfum_lock_scan' );
		Jobs::unschedule( 'scan' );
		$this->library = new LargeLibrary();
	}

	public function tear_down() {
		Jobs::unschedule( 'scan' );
		delete_option( 'perfum_scan' );
		$this->library->clean();
		unset( $_GET['tab'] );
		parent::tear_down();
	}

	public function test_whole_scan_stays_within_the_budgets(): void {
		global $wpdb;
		$built = microtime( true );
		$this->library->build();
		$build_seconds = microtime( true ) - $built;
		$this->assertLessThan( 120, $build_seconds, 'The fixture builds in under 2 minutes.' );

		$planner = new Planner();
		$planner->register( 5 );

		$queries = $wpdb->num_queries;
		$started = microtime( true );
		$this->assertTrue( $planner->start() );
		$this->assertLessThan( 1, microtime( true ) - $started, 'start() returns in under a second.' );
		$this->assertLessThanOrEqual( 5, $wpdb->num_queries - $queries, 'start() runs at most 5 queries.' );

		$steps   = 0;
		$slowest = 0.0;
		$phase   = '';
		$done    = 0;
		while ( 'running' === Jobs::status( 'scan' )['state'] && $steps < 3000 ) {
			$t = microtime( true );
			Jobs::run_step( 'scan' );
			$took    = microtime( true ) - $t;
			$slowest = max( $slowest, $took );
			$this->assertLessThan( 5, $took, 'Step ' . ( $steps + 1 ) . ' (' . $phase . ') ran over 5 seconds.' );
			$cursor = Jobs::status( 'scan' )['cursor'];
			if ( is_array( $cursor ) && $cursor['phase'] === $phase ) {
				$items = $cursor['done'] - $done;
				$limit = self::STEP_ITEMS[ $phase ] ?? 500;
				$this->assertLessThanOrEqual( $limit, $items, "A {$phase} step handled $items items." );
			}
			$phase = is_array( $cursor ) ? (string) $cursor['phase'] : '';
			$done  = is_array( $cursor ) ? (int) $cursor['done'] : 0;
			++$steps;
		}
		fwrite( STDERR, sprintf( "\nLarge library: fixture %.1fs, %d steps, slowest step %.2fs\n", $build_seconds, $steps, $slowest ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$this->assertSame( 'done', $planner->status()['state'], (string) $planner->status()['error'] );
		$last = $planner->last();
		$this->assertNotNull( $last );
		$this->assertSame( 0, $last['unreadable_count'], '1 MB bodies are read.' );
		$expected = $this->library->expected();
		$counts   = $last['counts'];
		$this->assertSame( $expected['used'], $counts['used'] );
		$this->assertSame( $expected['unused'], $counts['unused'] );
		$this->assertSame( $expected['cant_tell'], $counts['cant_tell'] );
		$this->assertSame( 20000, $counts['all'] );

		$this->assert_screen_budgets( $planner, (int) $last['id'] );
	}

	/**
	 * A page of 50 rows on the Unused tab, and the screen, each within 15 queries (F7).
	 *
	 * @param Planner $planner Planner.
	 * @param int     $scan_id Finished scan.
	 */
	private function assert_screen_budgets( Planner $planner, int $scan_id ): void {
		global $wpdb;
		$before = $wpdb->num_queries;
		$rows   = ( new Store() )->page( $scan_id, Store::UNUSED, 'size', 'desc', 1, 50 );
		$this->assertCount( 50, $rows );
		$this->assertLessThanOrEqual( 15, $wpdb->num_queries - $before, 'Store::page() query count.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'media_page_performant-unused-media' );
		$_GET['tab'] = 'unused';
		$screen      = new Screen( $planner );
		$before      = $wpdb->num_queries;
		ob_start();
		$screen->render();
		$html = (string) ob_get_clean();
		$this->assertLessThanOrEqual( 15, $wpdb->num_queries - $before, 'Screen render query count.' );
		$this->assertStringContainsString( 'perfum-screen', $html );
	}

	public function test_a_value_over_the_read_limit_is_unreadable_and_one_under_it_is_read(): void {
		add_filter(
			'get_attached_file',
			static fn() => DIR_TESTDATA . '/images/canola.jpg'
		);
		$files = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$files[] = self::factory()->attachment->create();
		}
		$post = self::factory()->post->create( array( 'post_title' => 'Big meta' ) );
		update_post_meta( $post, 'perfum_big', str_repeat( 'x', 1000000 ) . ' wp-image-' . $files[0] );
		update_post_meta( $post, 'perfum_too_big', str_repeat( 'x', 2621440 ) );

		$planner = new Planner();
		$planner->register( 5 );
		$planner->start();
		$steps = 0;
		while ( $steps < 300 && 'running' === Jobs::status( 'scan' )['state'] ) {
			Jobs::run_step( 'scan' );
			++$steps;
		}
		$this->assertSame( 'done', $planner->status()['state'] );
		$last = $planner->last();
		$this->assertSame( 1, $last['unreadable_count'] );
		$row = ( new Store() )->get( (int) $last['id'], $files[0] );
		$this->assertSame( Store::USED, $row['state'], 'A 1 MB value is read.' );
		$other = ( new Store() )->get( (int) $last['id'], $files[1] );
		$this->assertSame( Store::CANT_TELL, $other['state'] );
		$this->assertSame( 'unreadable', $other['cause'] );
	}
}
