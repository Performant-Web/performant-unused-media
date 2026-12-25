<?php
/**
 * Scan\Classifier: Used or Unused, and "Attached to" evidence (F2).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Tests\Fixtures\RefPhase;
use Performant\UnusedMedia\Tests\Fixtures\ScanCase;

require_once __DIR__ . '/Fixtures/ScanCase.php';

/**
 * Runs whole scans with Jobs::run_step( 'scan' ).
 */
class ClassifierTest extends ScanCase {

	public function test_evidence_makes_used_and_no_evidence_makes_unused() {
		$used          = self::factory()->attachment->create();
		$unused        = self::factory()->attachment->create();
		RefPhase::$ids = array( $used );
		$last          = $this->scan();
		$this->assertSame( array( 'refs' ), $last['sources'] );
		$this->assertSame( array(), $last['builders'] );
		$this->assertSame( 'used', $this->row( $used )['state'] );
		$this->assertSame( '', $this->row( $used )['cause'] );
		$this->assertSame( 'unused', $this->row( $unused )['state'] );
		$this->assertSame( '', $this->row( $unused )['cause'] );
		$this->assertSame( 1, $last['counts']['used'] );
		$this->assertSame( 1, $last['counts']['unused'] );
	}

	public function test_attached_to_a_page_is_used_with_its_title() {
		$page    = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'About us',
			)
		);
		$trashed = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Old page',
			)
		);
		wp_trash_post( $trashed );
		$draft    = self::factory()->post->create(
			array(
				'post_title'  => 'Soon',
				'post_status' => 'draft',
			)
		);
		$on_page  = self::factory()->attachment->create( array( 'post_parent' => $page ) );
		$on_trash = self::factory()->attachment->create( array( 'post_parent' => $trashed ) );
		$on_draft = self::factory()->attachment->create( array( 'post_parent' => $draft ) );
		$orphan   = self::factory()->attachment->create( array( 'post_parent' => 999999 ) );
		$on_media = self::factory()->attachment->create( array( 'post_parent' => $orphan ) );

		$last   = $this->scan( false );
		$places = ( new Store() )->places( (int) $last['id'], array( $on_page, $on_trash, $on_draft, $orphan, $on_media ) );

		$this->assertSame( 'used', $this->row( $on_page )['state'] );
		$this->assertSame( 'attached', $places[ $on_page ][0]['type'] );
		$this->assertSame( $page, $places[ $on_page ][0]['source_id'] );
		$this->assertSame( 'Attached to About us', $places[ $on_page ][0]['label'] );
		$this->assertSame( 'used', $this->row( $on_trash )['state'] );
		$this->assertSame( 'Attached to Old page (in trash)', $places[ $on_trash ][0]['label'] );
		$this->assertSame( 'Attached to Soon (draft)', $places[ $on_draft ][0]['label'] );
		$this->assertSame( 'unused', $this->row( $orphan )['state'] );
		$this->assertArrayNotHasKey( $orphan, $places );
		$this->assertSame( 'unused', $this->row( $on_media )['state'] );
		$this->assertSame( 1, $this->row( $on_page )['evidence_count'] );
	}

	public function test_1200_files_are_classified_in_3_batches_in_id_order() {
		global $wpdb;
		$ids = array();
		for ( $i = 0; $i < 1200; $i++ ) {
			$ids[] = self::factory()->attachment->create();
		}
		sort( $ids );
		$this->planner( false )->start();
		for ( $i = 0; $i < 10; $i++ ) {
			if ( 'classify' === Jobs::status( 'scan' )['data']['current']['phase'] ) {
				break;
			}
			Jobs::run_step( 'scan' );
		}
		$table = Lifecycle::table( 'results' );
		foreach ( array( 500, 1000, 1200 ) as $expected ) {
			Jobs::run_step( 'scan' );
			$done = array_map( 'intval', $wpdb->get_col( "SELECT media_id FROM {$table} WHERE scan_id = 1 AND cause <> 'incomplete' ORDER BY media_id" ) ); // phpcs:ignore WordPress.DB
			$this->assertSame( array_slice( $ids, 0, $expected ), $done );
		}
		$this->assertSame( 'retire', Jobs::status( 'scan' )['data']['current']['phase'] );
	}
}
