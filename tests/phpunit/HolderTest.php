<?php
/**
 * Hold\Holder and POST /hold: hold, skip, release, the Held list.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Tests\Fixtures\RefPhase;
use Performant\UnusedMedia\Tests\Fixtures\HoldCase;

require_once __DIR__ . '/Fixtures/HoldCase.php';

/**
 * Hold, skip, release and the Held list.
 */
class HolderTest extends HoldCase {

	public function test_hold_sets_only_the_flag(): void {
		$ids = $this->media( 12 );
		$id  = $ids[0];
		$this->scan();
		$file     = get_attached_file( $id );
		$hash     = md5_file( $file );
		$modified = get_post( $id )->post_modified;
		$attached = get_post_meta( $id, '_wp_attached_file', true );
		$res      = $this->call( '/hold', $ids );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertCount( 12, $res->get_data()['held'] );
		$this->assertSame( 12 * ( $this->row( $id )['size'] ), $res->get_data()['held_bytes'] );
		foreach ( $ids as $one ) {
			$this->assertGreaterThan( 0, (int) get_post_meta( $one, '_perfum_held', true ) );
		}
		clean_post_cache( $id );
		$this->assertSame( $hash, md5_file( $file ) );
		$this->assertSame( $modified, get_post( $id )->post_modified );
		$this->assertSame( $attached, get_post_meta( $id, '_wp_attached_file', true ) );
		$this->assertFileExists( $file );
	}

	public function test_held_files_keep_their_url_and_bytes(): void {
		$ids     = $this->media( 12 );
		$uploads = wp_get_upload_dir();
		$before  = array();
		foreach ( $ids as $id ) {
			$path          = $uploads['basedir'] . '/' . get_post_meta( $id, '_wp_attached_file', true );
			$before[ $id ] = array( $path, md5_file( $path ) );
		}
		$this->scan();
		$this->assertCount( 12, $this->call( '/hold', $ids )->get_data()['held'] );
		foreach ( $ids as $id ) {
			list( $path, $hash ) = $before[ $id ];
			$url                 = wp_get_attachment_url( $id );
			$this->assertStringStartsWith( $uploads['baseurl'] . '/', $url );
			$this->assertSame( $path, $uploads['basedir'] . substr( $url, strlen( $uploads['baseurl'] ) ) );
			$this->assertFileExists( $path );
			$this->assertSame( $hash, md5_file( $path ) );
		}
	}

	public function test_a_file_gone_since_the_scan_is_cant_tell_now(): void {
		list( $id ) = $this->media( 1 );
		$this->scan();
		$this->assertSame( 'unused', $this->row( $id )['state'] );
		$this->missing = array( $id );
		$data          = $this->call( '/hold', array( $id ) )->get_data();
		$this->assertSame( array(), $data['held'] );
		$this->assertStringStartsWith( "Can't tell now: ", $data['skipped'][0]['reason'] );
		$this->assertFalse( metadata_exists( 'post', $id, '_perfum_held' ) );
	}

	public function test_used_cant_tell_and_edited_are_skipped(): void {
		list( $used, $cant, $edited, $free ) = $this->media( 4 );
		RefPhase::$ids                       = array( $used );
		$this->missing                       = array( $cant );
		$this->scan();
		wp_update_post(
			array(
				'ID'           => self::factory()->post->create(),
				'post_content' => '<img class="wp-image-' . $edited . '">',
			)
		);
		$data = $this->call( '/hold', array( $used, $cant, $edited, $free ) )->get_data();
		$this->assertSame( array( $free ), $data['held'] );
		$reasons = array_column( $data['skipped'], 'reason', 'id' );
		$this->assertSame( 'Not Unused in the last scan', $reasons[ $used ] );
		$this->assertSame( 'Not Unused in the last scan', $reasons[ $cant ] );
		$this->assertStringStartsWith( 'Now in use', $reasons[ $edited ] );
		$this->assertEmpty( get_post_meta( $edited, '_perfum_held', true ) );
		$again = $this->call( '/hold', array( $free ) )->get_data();
		$this->assertSame( 'Already held', $again['skipped'][0]['reason'] );
	}

	public function test_limits_permission_and_running_scan(): void {
		$ids = $this->media( 1 );
		$this->scan();
		$this->assertSame( 400, $this->call( '/hold', range( 1, 21 ) )->get_status() );
		$this->assertSame( 400, $this->call( '/hold', array() )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( '/hold', $ids )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->planner()->start();
		$res = $this->call( '/hold', $ids );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'perfum_job_running', $res->get_data()['code'] );
	}

	public function test_a_held_file_later_used_is_released(): void {
		list( $a, $b ) = $this->media( 2, 'Rel' );
		$this->scan();
		$this->call( '/hold', array( $a, $b ) );
		RefPhase::$ids = array( $b );
		$last          = $this->scan();
		$this->assertSame( 'used', $this->row( $b )['state'] );
		$this->assertEmpty( get_post_meta( $b, '_perfum_held', true ) );
		$this->assertNotEmpty( get_post_meta( $a, '_perfum_held', true ) );
		$this->assertSame( 1, $last['released']['count'] );
		$this->assertSame( array( 'Rel 1' ), $last['released']['titles'] );
	}

	public function test_held_list_oldest_first(): void {
		list( $a, $b, $c ) = $this->media( 3 );
		$this->scan();
		update_post_meta( $a, '_perfum_held', 3000 );
		update_post_meta( $b, '_perfum_held', 1000 );
		update_post_meta( $c, '_perfum_held', 1000 );
		$data = $this->call( '/items', array( 'state' => 'held' ), 'GET' )->get_data();
		$this->assertSame( array( $b, $c, $a ), array_column( $data['items'], 'id' ) );
		$this->assertSame( 1000, $data['items'][0]['held_at'] );
		$this->assertSame( 1000 + 30 * DAY_IN_SECONDS, $data['items'][0]['deletable_at'] );
		$this->assertSame( 3, $data['counts']['held'] );
		$all = $this->call( '/items', array(), 'GET' )->get_data();
		$this->assertNotNull( $all['items'][0]['held_at'] );
	}

	public function test_deletable_at_follows_the_hold_days_filter(): void {
		list( $id ) = $this->media( 1 );
		$this->scan();
		update_post_meta( $id, '_perfum_held', 1000 );
		$days = static function () {
			return 45;
		};
		add_filter( 'perfum_hold_days', $days );
		$data = $this->call( '/items', array( 'state' => 'held' ), 'GET' )->get_data();
		remove_filter( 'perfum_hold_days', $days );
		$this->assertSame( 1000, $data['items'][0]['held_at'] );
		$this->assertSame( 1000 + 45 * DAY_IN_SECONDS, $data['items'][0]['deletable_at'] );
	}
}
