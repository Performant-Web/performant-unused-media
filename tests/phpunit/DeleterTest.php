<?php
/**
 * Hold\Deleter and POST /delete, GET /deleted.csv (F6).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Tests\Fixtures\DeleteCase;
use WP_REST_Request;

require_once __DIR__ . '/Fixtures/DeleteCase.php';

/**
 * Permanent delete, its record and retention.
 */
class DeleterTest extends DeleteCase {

	private function check_ids( array $ids ): array {
		return $this->post_delete(
			array(
				'ids'   => $ids,
				'check' => true,
			)
		)->get_data();
	}

	private function delete_ids( array $ids, int $offset = 0, ?int $confirm = null ): array {
		return $this->post_delete(
			array(
				'ids'     => $ids,
				'confirm' => $confirm ?? count( $ids ),
				'offset'  => $offset,
			)
		)->get_data();
	}

	public function test_files_held_29_days_are_left_out_and_survive_delete(): void {
		$ids  = $this->held( 2, 29 );
		$data = $this->check_ids( $ids );
		$this->assertSame( array(), $data['deletable'] );
		$this->assertStringStartsWith( 'Held 29 days', $data['left_out'][0]['reason'] );
		$res = $this->delete_ids( $ids );
		$this->assertCount( 2, $res['skipped'] );
		$this->assertFileExists( get_attached_file( $ids[0] ) );
		$this->assertNotNull( get_post( $ids[1] ) );
	}

	public function test_recheck_leaves_out_used_and_missing_files_then_delete_removes_the_rest(): void {
		$ids  = $this->held( 8 );
		$post = self::factory()->post->create( array( 'post_content' => '' ) );
		update_post_meta( $post, '_thumbnail_id', $ids[0] );
		wp_delete_file( get_attached_file( $ids[1] ) );
		$data = $this->check_ids( $ids );
		$this->assertCount( 6, $data['deletable'] );
		$this->assertCount( 2, $data['left_out'] );
		$reasons = implode( '|', array_column( $data['left_out'], 'reason' ) );
		$this->assertStringContainsString( 'Now in use:', $reasons );
		$this->assertStringContainsString( "Can't tell now:", $reasons );

		$good  = array_column( $data['deletable'], 'id' );
		$files = array();
		foreach ( $good as $id ) {
			$files[ $id ] = $this->files( $id );
		}
		$bad = $this->post_delete(
			array(
				'ids'     => $good,
				'confirm' => 5,
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 0, $this->record_count() );
		$this->assertNotNull( get_post( $good[0] ) );

		$res = $this->delete_ids( $good );
		$this->assertCount( 6, $res['deleted'] );
		$this->assertNull( $res['next'] );
		$this->assertSame( 6, $this->record_count() );
		foreach ( $files as $id => $paths ) {
			$this->assertNull( get_post( $id ) );
			$this->assertFalse( metadata_exists( 'post', $id, '_wp_attached_file' ) );
			foreach ( $paths as $path ) {
				$this->assertFileDoesNotExist( $path );
			}
		}
		$this->assertNotNull( get_post( $ids[0] ) );
	}

	public function test_45_files_go_in_three_requests(): void {
		$ids   = $this->held( 45 );
		$sizes = array();
		foreach ( array( 0, 20, 40 ) as $offset ) {
			$res     = $this->delete_ids( $ids, $offset );
			$sizes[] = count( $res['deleted'] );
		}
		$this->assertSame( array( 20, 20, 5 ), $sizes );
		$this->assertSame( 45, $this->record_count() );
	}

	public function test_batch_next_points_on_while_files_remain(): void {
		$ids = $this->held( 21 );
		$this->assertSame( 20, $this->delete_ids( $ids )['next'] );
	}

	public function test_a_user_without_delete_post_for_a_file_has_it_skipped(): void {
		$ids = $this->held( 2 );
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap, $user, $args ) use ( $ids ) {
				return 'delete_post' === $cap && (int) ( $args[0] ?? 0 ) === $ids[0] ? array( 'do_not_allow' ) : $caps;
			},
			10,
			4
		);
		$res = $this->delete_ids( $ids );
		$this->assertCount( 1, $res['deleted'] );
		$this->assertSame( "You can't delete this file", $res['skipped'][0]['reason'] );
		$this->assertNotNull( get_post( $ids[0] ) );
	}

	public function test_a_failed_delete_stops_the_batch_and_the_csv_holds_what_went(): void {
		$ids = $this->held( 5 );
		add_filter(
			'pre_delete_attachment',
			static fn( $check, $post ) => (int) $post->ID === $ids[2] ? false : $check,
			10,
			2
		);
		$res = $this->delete_ids( $ids );
		$this->assertCount( 2, $res['deleted'] );
		$this->assertSame( $ids[2], $res['error']['id'] );
		$this->assertSame( 2, $res['next'] );
		$this->assertNotNull( get_post( $ids[3] ) );
		$csv = $this->server->dispatch( new WP_REST_Request( 'GET', '/performant-unused-media/v1/deleted.csv' ) )->get_data();
		$this->assertCount( 3, array_filter( explode( "\r\n", $csv ) ), 'header and 2 rows' );
	}

	public function test_hold_days_filter_cannot_go_below_30_and_can_go_above(): void {
		$ids = $this->held( 1, 31 );
		add_filter( 'perfum_hold_days', static fn() => 10 );
		$this->assertCount( 1, $this->check_ids( $ids )['deletable'] );
		$young = $this->held( 1, 29 );
		$this->assertCount( 0, $this->check_ids( $young )['deletable'] );
		add_filter( 'perfum_hold_days', static fn() => 60, 20 );
		$this->assertCount( 0, $this->check_ids( $ids )['deletable'] );
	}

	public function test_a_file_in_an_unwritable_folder_is_kept_with_its_entry_and_flag(): void {
		$ids     = $this->held( 2 );
		$files   = $this->files( $ids[0] );
		$flag    = get_post_meta( $ids[0], '_perfum_held', true );
		$deleter = $this->unwritable_deleter();
		$res     = $deleter->delete( $ids, 0 );
		$this->assertSame( array(), $res['deleted'] );
		$this->assertCount( 2, $res['skipped'] );
		$this->assertSame( 'The uploads folder is not writable, so this file was kept.', $res['skipped'][0]['reason'] );
		$this->assertArrayNotHasKey( 'error', $res );
		$this->assertNotNull( get_post( $ids[0] ) );
		$this->assertSame( $flag, get_post_meta( $ids[0], '_perfum_held', true ) );
		foreach ( $files as $path ) {
			$this->assertFileExists( $path );
		}
		$this->assertSame( 0, $this->record_count() );
		$this->assertCount( 0, $deleter->check( $ids )['deletable'] );
	}

	/**
	 * Scan, hold and restore have no writable check to fail: they only read files and set a meta flag.
	 * This pins that they succeed and leave every file byte for byte as it was.
	 */
	public function test_scan_hold_and_restore_succeed_and_write_nothing_to_uploads(): void {
		$ids    = $this->media( 3 );
		$hashes = array();
		foreach ( $ids as $id ) {
			foreach ( $this->files( $id ) as $path ) {
				$hashes[ $path ] = md5_file( $path );
			}
		}
		$this->scan();
		$hold = $this->call( '/hold', $ids );
		$this->assertCount( 3, $hold->get_data()['held'], wp_json_encode( $hold->get_data() ) );
		$restore = $this->call( '/restore', $ids );
		$this->assertCount( 3, $restore->get_data()['restored'], wp_json_encode( $restore->get_data() ) );
		foreach ( $hashes as $path => $hash ) {
			$this->assertSame( $hash, md5_file( $path ), $path );
		}
	}

	private function deleter(): \Performant\UnusedMedia\Hold\Deleter {
		$store   = new \Performant\UnusedMedia\Results\Store();
		$planner = new \Performant\UnusedMedia\Scan\Planner();
		return new \Performant\UnusedMedia\Hold\Deleter( new \Performant\UnusedMedia\Hold\Holder( new \Performant\UnusedMedia\Scan\Index(), $store, $planner ), $store, $planner );
	}

	public function test_csv_order_since_and_formula_neutralising(): void {
		global $wpdb;
		$table = Lifecycle::table( 'deleted' );
		$rows  = array(
			array( '=cmd.jpg', 1 ),
			array( 'b.jpg', 3 ),
		);
		foreach ( $rows as $i => $row ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (media_id, file_name, size, held_at, deleted_at, user_id) VALUES (%d, %s, 5, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL -%d DAY), 0)", $i + 1, $row[0], $row[1] ) ); // phpcs:ignore WordPress.DB
		}
		$lines = array_values( array_filter( explode( "\r\n", $this->deleter()->csv() ) ) );
		$this->assertSame( '"ID","File name","Size (bytes)","Held date","Deleted date","User"', $lines[0] );
		$this->assertStringContainsString( '"b.jpg"', $lines[1] );
		$this->assertStringContainsString( '"\'=cmd.jpg"', $lines[2] );
		$this->assertCount( 2, array_filter( explode( "\r\n", $this->deleter()->csv( time() - 2 * DAY_IN_SECONDS ) ) ) );
		$this->assertCount( 1, array_filter( explode( "\r\n", $this->deleter()->csv( time() + DAY_IN_SECONDS ) ) ) );
	}

	public function test_retention_prunes_old_rows_and_caps_at_10000(): void {
		global $wpdb;
		$table = Lifecycle::table( 'deleted' );
		$wpdb->query( "INSERT INTO {$table} (media_id, file_name, size, held_at, deleted_at, user_id) VALUES (1,'old.jpg',1,'2020-01-01 00:00:00', DATE_ADD(UTC_TIMESTAMP(), INTERVAL -91 DAY), 0)" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "INSERT INTO {$table} (media_id, file_name, size, held_at, deleted_at, user_id) SELECT 2,'n.jpg',1,UTC_TIMESTAMP(),UTC_TIMESTAMP(),0 FROM {$wpdb->posts} LIMIT 0" ); // phpcs:ignore WordPress.DB
		$values = implode( ',', array_fill( 0, 10005, "(2,'n.jpg',1,UTC_TIMESTAMP(),UTC_TIMESTAMP(),0)" ) );
		$wpdb->query( "INSERT INTO {$table} (media_id, file_name, size, held_at, deleted_at, user_id) VALUES {$values}" ); // phpcs:ignore WordPress.DB
		$ids = $this->held( 1 );
		$this->delete_ids( $ids );
		$this->assertSame( 10000, $this->record_count() );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE file_name = 'old.jpg'" ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE media_id = {$ids[0]}" ) ); // phpcs:ignore WordPress.DB
	}
}
