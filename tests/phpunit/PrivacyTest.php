<?php
/**
 * The personal-data exporter and eraser for the deleted-files record (SPEC §13).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Lifecycle;
use WP_UnitTestCase;

/**
 * Export and anonymise the user ID kept in {prefix}perfum_deleted.
 */
class PrivacyTest extends WP_UnitTestCase {

	private const KEY = 'performant-unused-media';

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'deleted' ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Insert record rows for a user.
	 *
	 * @param int $user_id User ID.
	 * @param int $n       How many.
	 */
	private function rows( int $user_id, int $n ): void {
		global $wpdb;
		$table  = Lifecycle::table( 'deleted' );
		$values = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$values[] = $wpdb->prepare( '(%d, %s, %d, %s, %s, %d)', 1000 + $i, "photo-{$user_id}-{$i}.jpg", 2048, '2026-11-01 10:00:00', gmdate( 'Y-m-d H:i:s' ), $user_id );
		}
		$wpdb->query( "INSERT INTO {$table} (media_id, file_name, size, held_at, deleted_at, user_id) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB
	}

	private function privacy_callback( string $filter ): callable {
		$all = apply_filters( $filter, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$this->assertArrayHasKey( self::KEY, $all );
		return $all[ self::KEY ]['callback'];
	}

	private function user_rows( int $user_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT file_name, held_at, deleted_at FROM ' . Lifecycle::table( 'deleted' ) . ' WHERE user_id = %d ORDER BY id', $user_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	public function test_both_callbacks_are_registered(): void {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$this->assertSame( 'Performant Unused Media: deleted files', $exporters[ self::KEY ]['exporter_friendly_name'] );
		$this->assertIsCallable( $exporters[ self::KEY ]['callback'] );
		$this->assertSame( 'Performant Unused Media: deleted files', $erasers[ self::KEY ]['eraser_friendly_name'] );
		$this->assertIsCallable( $erasers[ self::KEY ]['callback'] );
	}

	public function test_export_returns_one_item_per_row_with_four_fields(): void {
		$user  = self::factory()->user->create( array( 'user_email' => 'ann@example.org' ) );
		$other = self::factory()->user->create();
		$this->rows( $user, 3 );
		$this->rows( $other, 2 );
		$out = call_user_func( $this->privacy_callback( 'wp_privacy_personal_data_exporters' ), 'ann@example.org', 1 );
		$this->assertTrue( $out['done'] );
		$this->assertCount( 3, $out['data'] );
		$item = $out['data'][0];
		$this->assertSame( 'perfum-deleted', $item['group_id'] );
		$this->assertSame( 'Media files you deleted', $item['group_label'] );
		$this->assertSame( array( 'File name', 'Size', 'Held date', 'Deleted date' ), array_column( $item['data'], 'name' ) );
		$this->assertSame( "photo-{$user}-0.jpg", $item['data'][0]['value'] );
		$this->assertSame( get_date_from_gmt( '2026-11-01 10:00:00', 'Y-m-d H:i:s' ), $item['data'][2]['value'] );
	}

	public function test_export_for_an_unknown_email_is_empty_and_done(): void {
		$out = call_user_func( $this->privacy_callback( 'wp_privacy_personal_data_exporters' ), 'nobody@example.org', 1 );
		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			$out
		);
	}

	public function test_501_rows_export_over_two_pages(): void {
		$user = self::factory()->user->create( array( 'user_email' => 'bob@example.org' ) );
		$this->rows( $user, 501 );
		$export = $this->privacy_callback( 'wp_privacy_personal_data_exporters' );
		$first  = call_user_func( $export, 'bob@example.org', 1 );
		$this->assertCount( 500, $first['data'] );
		$this->assertFalse( $first['done'] );
		$second = call_user_func( $export, 'bob@example.org', 2 );
		$this->assertCount( 1, $second['data'] );
		$this->assertTrue( $second['done'] );
		$this->assertSame( "photo-{$user}-500.jpg", $second['data'][0]['data'][0]['value'] );
	}

	public function test_erase_anonymises_only_that_users_rows_and_keeps_files_and_dates(): void {
		$user  = self::factory()->user->create( array( 'user_email' => 'cat@example.org' ) );
		$other = self::factory()->user->create();
		$this->rows( $user, 3 );
		$this->rows( $other, 2 );
		$before = $this->user_rows( $user );
		$erase  = $this->privacy_callback( 'wp_privacy_personal_data_erasers' );

		$out = call_user_func( $erase, 'cat@example.org', 1 );
		$this->assertTrue( $out['items_removed'] );
		$this->assertFalse( $out['items_retained'] );
		$this->assertTrue( $out['done'] );
		$this->assertSame( array(), $this->user_rows( $user ) );
		$this->assertSame( $before, $this->user_rows( 0 ) );
		$this->assertCount( 2, $this->user_rows( $other ) );

		$again = call_user_func( $erase, 'cat@example.org', 1 );
		$this->assertFalse( $again['items_removed'] );
		$this->assertTrue( $again['done'] );
	}
}
