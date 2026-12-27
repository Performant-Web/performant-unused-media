<?php
/**
 * POST /restore: remove the flag and nothing else.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Tests\Fixtures\HoldCase;

require_once __DIR__ . '/Fixtures/HoldCase.php';

/**
 * Restore through the REST route.
 */
class RestoreTest extends HoldCase {

	public function test_restore_fifty_removes_only_the_flags(): void {
		$ids = $this->media( 50 );
		foreach ( $ids as $id ) {
			update_post_meta( $id, '_perfum_held', 1000 );
			update_post_meta( $id, 'keep_me', 'x' );
		}
		$hash = md5_file( get_attached_file( $ids[0] ) );
		$res  = $this->call( '/restore', $ids );
		$this->assertSame( 200, $res->get_status() );
		$this->assertCount( 50, $res->get_data()['restored'] );
		foreach ( $ids as $id ) {
			$this->assertFalse( metadata_exists( 'post', $id, '_perfum_held' ) );
			$this->assertSame( 'x', get_post_meta( $id, 'keep_me', true ) );
		}
		$this->assertSame( $hash, md5_file( get_attached_file( $ids[0] ) ) );
	}

	public function test_not_held_is_skipped_and_101_is_refused(): void {
		list( $id ) = $this->media( 1 );
		$data       = $this->call( '/restore', array( $id ) )->get_data();
		$this->assertSame( 'Not held', $data['skipped'][0]['reason'] );
		$this->assertSame( 400, $this->call( '/restore', range( 1, 101 ) )->get_status() );
	}

	public function test_restore_runs_while_a_scan_runs_and_hold_does_not(): void {
		list( $held, $free ) = $this->media( 2 );
		$this->scan();
		update_post_meta( $held, '_perfum_held', 1000 );
		$this->planner()->start();
		$this->assertSame( 'running', $this->planner()->status()['state'] );
		$res = $this->call( '/restore', array( $held ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( array( $held ), $res->get_data()['restored'] );
		$this->assertFalse( metadata_exists( 'post', $held, '_perfum_held' ) );
		$hold = $this->call( '/hold', array( $free ) );
		$this->assertSame( 409, $hold->get_status() );
		$this->assertSame( 'perfum_job_running', $hold->get_data()['code'] );
	}
}
