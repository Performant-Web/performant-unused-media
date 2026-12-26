<?php
/**
 * Shared set-up for the delete tests: real files in the uploads folder.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests\Fixtures;

use WP_REST_Request;

require_once __DIR__ . '/HoldCase.php';

/**
 * Held fixtures and a /delete caller. The fixture file filter is removed so deletes touch only uploads copies.
 */
abstract class DeleteCase extends HoldCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'get_attached_file', array( $this, 'attached_file' ), 10 );
	}

	/**
	 * Attachments held for the given number of days.
	 *
	 * @param int $n    How many.
	 * @param int $days Days held.
	 * @return int[]
	 */
	protected function held( int $n, int $days = 31 ): array {
		$ids = $this->media( $n );
		foreach ( $ids as $id ) {
			update_post_meta( $id, '_perfum_held', time() - $days * DAY_IN_SECONDS - 60 );
		}
		return $ids;
	}

	/**
	 * POST /delete.
	 *
	 * @param array<string,mixed> $body Body.
	 */
	protected function post_delete( array $body ) {
		$request = new WP_REST_Request( 'POST', '/performant-unused-media/v1/delete' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		return $this->server->dispatch( $request );
	}

	/**
	 * All files of an attachment on disk (original and sizes).
	 *
	 * @param int $id Attachment ID.
	 * @return string[]
	 */
	protected function files( int $id ): array {
		$main = get_attached_file( $id );
		$out  = array( $main );
		foreach ( (array) ( wp_get_attachment_metadata( $id )['sizes'] ?? array() ) as $size ) {
			$out[] = dirname( $main ) . '/' . $size['file'];
		}
		return $out;
	}

	/**
	 * A Deleter that sees every uploads folder as not writable.
	 */
	protected function unwritable_deleter(): \Performant\UnusedMedia\Hold\Deleter {
		$store   = new \Performant\UnusedMedia\Results\Store();
		$planner = new \Performant\UnusedMedia\Scan\Planner();
		$holder  = new \Performant\UnusedMedia\Hold\Holder( new \Performant\UnusedMedia\Scan\Index(), $store, $planner );
		return new class( $holder, $store, $planner ) extends \Performant\UnusedMedia\Hold\Deleter {

			/**
			 * Never writable.
			 *
			 * @param string $dir Folder.
			 */
			protected function writable( string $dir ): bool {
				unset( $dir );
				return false;
			}
		};
	}

	/**
	 * Row count of the record.
	 */
	protected function record_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . \Performant\UnusedMedia\Lifecycle::table( 'deleted' ) ); // phpcs:ignore WordPress.DB
	}
}
