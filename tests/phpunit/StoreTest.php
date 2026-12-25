<?php
/**
 * Results\Store: scan results and evidence.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Results\Store;
use WP_UnitTestCase;

/**
 * Covers Store against real tables.
 */
class StoreTest extends WP_UnitTestCase {

	/**
	 * Store under test.
	 *
	 * @var Store
	 */
	private $store;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_all();
		Lifecycle::install();
		$this->store = new Store();
	}

	public function tear_down() {
		$this->drop_all();
		parent::tear_down();
	}

	private function drop_all(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $short ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table( $short ) ); // phpcs:ignore WordPress.DB
		}
	}

	private function rows( int $n, int $size = 10 ): array {
		$rows = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$rows[] = array(
				'media_id' => $i,
				'size'     => $size,
			);
		}
		return $rows;
	}

	private function count_rows( string $short, int $scan_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Lifecycle::table( $short ) . ' WHERE scan_id = %d', $scan_id ) ); // phpcs:ignore WordPress.DB
	}

	public function test_insert_rows_is_idempotent_and_cant_tell() {
		$this->store->insert_rows( 1, $this->rows( 3 ) );
		$this->store->insert_rows( 1, $this->rows( 3 ) );
		$this->assertSame( 3, $this->count_rows( 'results', 1 ) );
		$row = $this->store->get( 1, 2 );
		$this->assertSame( Store::CANT_TELL, $row['state'] );
		$this->assertSame( 'incomplete', $row['cause'] );
		$this->assertNull( $this->store->get( 1, 99 ) );
	}

	public function test_evidence_is_capped_at_20_with_full_count() {
		$this->store->insert_rows( 1, $this->rows( 1 ) );
		$refs = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$refs[] = array(
				'media_id'  => 1,
				'type'      => 'post',
				'source_id' => $i,
				'label'     => str_repeat( 'x', 300 ),
			);
		}
		$refs[] = array(
			'media_id'  => 77,
			'type'      => 'post',
			'source_id' => 1,
			'label'     => 'a',
		);
		$this->store->add_evidence( 1, $refs );
		$this->assertSame( 25, $this->store->get( 1, 1 )['evidence_count'] );
		$this->assertSame( 20, $this->count_rows( 'evidence', 1 ) );
		$places = $this->store->places( 1, array( 1, 77 ) );
		$this->assertSame( 191, strlen( $places[1][0]['label'] ) );
		$this->assertArrayNotHasKey( 77, $places );
	}

	public function test_states_counts_and_unused_bytes() {
		$this->store->insert_rows( 1, $this->rows( 4, 100 ) );
		$this->store->set_states(
			1,
			array(
				1 => array(
					'state' => Store::USED,
					'cause' => '',
				),
				2 => array(
					'state' => Store::UNUSED,
					'cause' => '',
				),
				3 => array(
					'state' => Store::UNUSED,
					'cause' => '',
				),
			)
		);
		$this->assertSame(
			array(
				'all'       => 4,
				'used'      => 1,
				'unused'    => 2,
				'cant_tell' => 1,
			),
			$this->store->counts( 1 )
		);
		$this->assertSame( 200, $this->store->unused_bytes( 1 ) );
	}

	public function test_page_ordering_whitelist_and_paging() {
		$rows = $this->rows( 120 );
		$this->store->insert_rows( 1, $rows );
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Lifecycle::table( 'results' ) . ' SET size = 500 WHERE media_id IN (7, 3)' ); // phpcs:ignore WordPress.DB
		$page = $this->store->page( 1, null, 'size', 'desc' );
		$this->assertSame( array( 3, 7, 1 ), array_slice( array_column( $page, 'media_id' ), 0, 3 ) );
		$evil = $this->store->page( 1, null, 'evil', 'desc' );
		$this->assertSame( $page, $evil );
		$p2 = $this->store->page( 1, null, 'media_id', 'asc', 2, 50 );
		$this->assertSame( range( 51, 100 ), array_column( $p2, 'media_id' ) );
		$this->assertSame( array(), $this->store->page( 1, Store::USED ) );
	}

	public function test_places_one_query_in_found_order_and_budget() {
		global $wpdb;
		$this->store->insert_rows( 1, $this->rows( 50 ) );
		$refs = array();
		foreach ( array( 5, 2, 5 ) as $i => $id ) {
			$refs[] = array(
				'media_id'  => $id,
				'type'      => 'post',
				'source_id' => $i + 1,
				'label'     => 'L' . $i,
			);
		}
		$this->store->add_evidence( 1, $refs );
		$before = $wpdb->num_queries;
		$this->store->counts( 1 );
		$this->store->unused_bytes( 1 );
		$page   = $this->store->page( 1, null );
		$places = $this->store->places( 1, array_column( $page, 'media_id' ) );
		$this->assertSame( 4, $wpdb->num_queries - $before );
		$this->assertSame( array( 1, 3 ), array_column( $places[5], 'source_id' ) );
	}

	public function test_purge_in_batches_keeps_scan() {
		foreach ( array( 1, 2, 3 ) as $scan ) {
			$this->store->insert_rows( $scan, $this->rows( 3 ) );
			$this->store->add_evidence(
				$scan,
				array(
					array(
						'media_id'  => 1,
						'type'      => 'post',
						'source_id' => 1,
						'label'     => 'a',
					),
					array(
						'media_id'  => 2,
						'type'      => 'post',
						'source_id' => 1,
						'label'     => 'a',
					),
				)
			);
		}
		$this->assertSame( 4, $this->store->purge( array( 3 ), 2 ) );
		$total = 4;
		do {
			$n      = $this->store->purge( array( 3 ), 2 );
			$total += $n;
		} while ( $n > 0 );
		$this->assertSame( 10, $total );
		$this->assertSame( 0, $this->count_rows( 'results', 1 ) + $this->count_rows( 'results', 2 ) + $this->count_rows( 'evidence', 1 ) + $this->count_rows( 'evidence', 2 ) );
		$this->assertSame( 3, $this->count_rows( 'results', 3 ) );
		$this->assertSame( 2, $this->count_rows( 'evidence', 3 ) );
	}

	public function test_missing_table_reads_empty_and_writes_throw() {
		$this->drop_all();
		$this->assertSame( 0, $this->store->counts( 1 )['all'] );
		$this->assertSame( 0, $this->store->unused_bytes( 1 ) );
		$this->assertSame( array(), $this->store->page( 1, null ) );
		$this->assertSame( array(), $this->store->places( 1, array( 1 ) ) );
		$this->assertNull( $this->store->get( 1, 1 ) );
		$this->expectException( \RuntimeException::class );
		$this->store->insert_rows( 1, $this->rows( 1 ) );
	}
}
