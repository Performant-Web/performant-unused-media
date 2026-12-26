<?php
/**
 * SPEC §12 Must never 1, 2, 3: no route deletes without a matching count, below the hold days, or when referenced.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Tests\Fixtures\DeleteCase;

require_once __DIR__ . '/Fixtures/DeleteCase.php';

/**
 * Every route, every unsafe request.
 */
class NeverDeleteTest extends DeleteCase {

	public function test_no_route_deletes_a_file_that_is_not_eligible(): void {
		$young  = $this->held( 1, 10 );
		$used   = $this->held( 1 );
		$unheld = $this->media( 1 );
		$cant   = $this->held( 1 );
		$post   = self::factory()->post->create();
		update_post_meta( $post, '_thumbnail_id', $used[0] );
		wp_delete_file( get_attached_file( $cant[0] ) );
		$all = array_merge( $young, $used, $unheld, $cant );

		$this->call( '/hold', $all );
		$this->call( '/restore', $all );
		$this->post_delete(
			array(
				'ids'   => $all,
				'check' => true,
			)
		);
		$this->post_delete( array( 'ids' => $all ) );
		$this->post_delete(
			array(
				'ids'     => $all,
				'confirm' => 3,
			)
		);
		$this->assertSame( 0, $this->record_count() );
		foreach ( $all as $id ) {
			$this->assertNotNull( get_post( $id ) );
		}

		$res = $this->post_delete(
			array(
				'ids'     => $all,
				'confirm' => count( $all ),
			)
		)->get_data();
		$this->assertCount( 4, $res['skipped'] );
		$this->assertSame( array(), $res['deleted'] );
		foreach ( $all as $id ) {
			$this->assertNotNull( get_post( $id ) );
		}
		$this->assertFileExists( get_attached_file( $used[0] ) );
	}
}
