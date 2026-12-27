<?php
/**
 * Orphans\Finder over 100,000 unowned files stays within the SPEC §10 batch limits (F9).
 *
 * Run in the dev stack with the large group (bin/check runs it with LargeLibraryTest).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

// phpcs:disable WordPress.WP.AlternativeFunctions -- the test reads the fixture's files and listing table directly.

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Orphans\Finder;
use Performant\UnusedMedia\Tests\Fixtures\LargeUploads;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/LargeUploads.php';

/**
 * Builds the large uploads folder once, then lists it one step at a time.
 *
 * @group large
 */
class OrphanLargeUploadsTest extends WP_UnitTestCase {

	/** Most directory entries one listing step may read (SPEC §10). */
	private const ENTRIES_PER_STEP = 2000;

	/** Most database queries start() may run (SPEC §10). */
	private const START_QUERIES = 5;

	/**
	 * Private uploads folder for this test.
	 *
	 * @var string
	 */
	private string $base = '';

	/**
	 * The fixture.
	 *
	 * @var LargeUploads|null
	 */
	private ?LargeUploads $uploads = null;

	/**
	 * Points uploads at the private folder while it is set.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $filter = null;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( Lifecycle::verify() ) {
			Lifecycle::install();
		}
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'orphans' ) ); // phpcs:ignore WordPress.DB
		delete_option( 'perfum_orphans' );
		delete_option( 'perfum_lock_orphans' );
		Jobs::unschedule( Finder::JOB );

		$this->base = sys_get_temp_dir() . '/perfum-large-uploads-' . getmypid();
		wp_mkdir_p( $this->base );
		$base         = $this->base;
		$this->filter = static function ( $dirs ) use ( $base ) {
			$dirs['basedir'] = $base;
			return $dirs;
		};
		add_filter( 'upload_dir', $this->filter );
	}

	public function tear_down() {
		Jobs::unschedule( Finder::JOB );
		remove_all_actions( 'perfum_orphans_step' );
		delete_option( 'perfum_orphans' );
		if ( $this->uploads ) {
			$this->uploads->clean();
		}
		$this->uploads = null;
		if ( $this->filter ) {
			remove_filter( 'upload_dir', $this->filter );
		}
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'orphans' ) ); // phpcs:ignore WordPress.DB
		parent::tear_down();
	}

	public function test_a_100000_file_folder_lists_in_batches_within_the_budgets(): void {
		global $wpdb;
		$this->uploads = new LargeUploads( $this->base );
		$this->uploads->build();
		foreach ( $this->uploads->attachment_files as $rel ) {
			$id = self::factory()->attachment->create();
			update_post_meta( $id, '_wp_attached_file', $rel );
		}

		$finder = new Finder();
		$finder->register( 5 );

		$queries = $wpdb->num_queries;
		$started = microtime( true );
		$this->assertTrue( $finder->start() );
		$this->assertLessThan( 1, microtime( true ) - $started, 'start() returns in under a second.' );
		$this->assertLessThanOrEqual( self::START_QUERIES, $wpdb->num_queries - $queries, 'start() runs at most 5 queries.' );

		$steps   = 0;
		$entries = 0;
		while ( 'running' === Jobs::status( Finder::JOB )['state'] && $steps < 5000 ) {
			$listing = 'list' === $finder->status()['phase'];
			$done    = Jobs::status( Finder::JOB )['done'];
			$t       = microtime( true );
			Jobs::run_step( Finder::JOB );
			$took = microtime( true ) - $t;
			$this->assertLessThan( 5, $took, 'Step ' . ( $steps + 1 ) . ' ran over 5 seconds.' );
			if ( $listing ) {
				$read = Jobs::status( Finder::JOB )['done'] - $done;
				$this->assertLessThanOrEqual( self::ENTRIES_PER_STEP, $read, 'Listing step ' . ( $steps + 1 ) . ' read too many directory entries.' );
				$entries += $read;
			}
			++$steps;
		}

		$status = $finder->status();
		$this->assertSame( 'done', Jobs::status( Finder::JOB )['state'], (string) $status['error'] );
		$this->assertTrue( $status['finished'] );
		$this->assertGreaterThan( 1, $steps, 'The listing takes more than one step.' );

		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT path FROM ' . Lifecycle::table( 'orphans' ) . ' WHERE scan_id = %d', $status['scan_id'] ) ); // phpcs:ignore WordPress.DB
		$this->assertCount( $this->uploads->unowned(), $rows, 'Every unowned file is listed, once.' );
		// Entries include the dot entries of each folder and the attachments, so the total is at least the unowned count.
		$this->assertGreaterThanOrEqual( $this->uploads->unowned(), $entries, 'The listing steps read every entry.' );
		$this->assertSame( array(), array_intersect( $this->uploads->attachment_files, $rows ), 'No attachment file is listed.' );
	}
}
