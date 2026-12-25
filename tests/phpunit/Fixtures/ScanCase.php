<?php
/**
 * Shared set-up for tests that run a whole scan.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests\Fixtures;

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Classifier;
use Performant\UnusedMedia\Scan\Planner;
use WP_UnitTestCase;

require_once __DIR__ . '/RefPhase.php';

/**
 * Real tables, a file on disk for every attachment except those listed in $missing, and a scan driver.
 */
abstract class ScanCase extends WP_UnitTestCase {

	/**
	 * Attachment IDs whose local file is absent.
	 *
	 * @var int[]
	 */
	protected array $missing = array();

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
		RefPhase::$ids        = array();
		RefPhase::$unreadable = 0;
		$this->missing        = array();
		add_filter( 'get_attached_file', array( $this, 'attached_file' ), 10, 2 );
	}

	public function tear_down() {
		remove_filter( 'get_attached_file', array( $this, 'attached_file' ), 10 );
		Jobs::unschedule( 'scan' );
		delete_option( 'perfum_scan' );
		$this->empty_tables();
		parent::tear_down();
	}

	/**
	 * Every attachment has a file on disk unless listed as missing.
	 *
	 * @param string|false $file Path.
	 * @param int          $id   Attachment ID.
	 * @return string|false
	 */
	public function attached_file( $file, $id ) {
		unset( $file );
		return in_array( (int) $id, $this->missing, true ) ? '/no/such/file.jpg' : DIR_TESTDATA . '/images/canola.jpg';
	}

	/**
	 * DELETE, not DROP: DDL would commit the test's transaction and leak attachments.
	 */
	private function empty_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $short ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $short ) ); // phpcs:ignore WordPress.DB
		}
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'attachment'" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * A Planner with the fixture source (or none) and the classify phase.
	 *
	 * @param bool $with_source Include RefPhase.
	 */
	protected function planner( bool $with_source = true ): Planner {
		$map     = $with_source ? array( 'refs' => RefPhase::class ) : array();
		$planner = new Planner( $map + array( 'classify' => Classifier::class ) );
		$planner->register( 30 );
		return $planner;
	}

	/**
	 * Run a scan to the end and return its summary.
	 *
	 * @param bool $with_source Include RefPhase.
	 * @return array<string,mixed>
	 */
	protected function scan( bool $with_source = true ): array {
		$planner = $this->planner( $with_source );
		$planner->start();
		for ( $i = 0; $i < 100; $i++ ) {
			if ( 'running' !== Jobs::status( 'scan' )['state'] ) {
				break;
			}
			Jobs::run_step( 'scan' );
		}
		$this->assertSame( 'done', $planner->status()['state'] );
		return $planner->last();
	}

	/**
	 * A file's row in the last scan.
	 *
	 * @param int $id Attachment ID.
	 * @return array{media_id:int, state:string, size:int, cause:string, evidence_count:int}
	 */
	protected function row( int $id ): array {
		$row = ( new Store() )->get( (int) ( new Planner() )->last()['id'], $id );
		$this->assertNotNull( $row );
		return $row;
	}
}
