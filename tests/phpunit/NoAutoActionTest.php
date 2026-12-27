<?php
/**
 * SPEC §12: a scheduled scan only scans. It holds, deletes and mails nothing.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Scan\Schedule;
use Performant\UnusedMedia\Tests\Fixtures\ScanCase;

require_once __DIR__ . '/Fixtures/ScanCase.php';

/**
 * The run() step, then the scan to its end.
 */
class NoAutoActionTest extends ScanCase {

	public function test_a_scheduled_scan_changes_nothing_but_the_results() {
		$ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		}
		$files = array_map( 'get_attached_file', $ids );
		$mails = 0;
		$count = static function () use ( &$mails ) {
			++$mails;
			return false;
		};
		add_filter( 'pre_wp_mail', $count );

		$schedule = new Schedule( $this->planner() );
		$schedule->run();
		for ( $i = 0; $i < 100; $i++ ) {
			if ( 'running' !== Jobs::status( 'scan' )['state'] ) {
				break;
			}
			Jobs::run_step( 'scan' );
		}
		remove_filter( 'pre_wp_mail', $count );

		$this->assertSame( 'done', Jobs::status( 'scan' )['state'] );
		foreach ( $ids as $n => $id ) {
			$this->assertSame( '', (string) get_post_meta( $id, '_perfum_held', true ) );
			$this->assertNotNull( get_post( $id ) );
			$this->assertFileExists( $files[ $n ] );
		}
		$this->assertSame( 3, (int) wp_count_posts( 'attachment' )->inherit );
		$this->assertSame( 0, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . \Performant\UnusedMedia\Lifecycle::table( 'deleted' ) ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 0, $mails );
	}
}
