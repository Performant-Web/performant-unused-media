<?php
/**
 * A scan phase for the Classifier tests.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests\Fixtures;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;

/**
 * Follows the phase contract in one batch: refers to the listed media IDs and reports a set number of unreadable posts.
 */
class RefPhase {

	/**
	 * Media IDs to refer to.
	 *
	 * @var int[]
	 */
	public static array $ids = array();

	/**
	 * Unreadable labels to return.
	 *
	 * @var int
	 */
	public static int $unreadable = 0;

	/**
	 * Keep nothing.
	 *
	 * @param Index $index Index.
	 * @param Store $store Store.
	 */
	public function __construct( Index $index, Store $store ) {
		unset( $index, $store );
	}

	/**
	 * One item.
	 */
	public function total(): int {
		return 1;
	}

	/**
	 * The only batch.
	 *
	 * @param int                 $after    Cursor.
	 * @param float               $deadline Unused.
	 * @param array<string,mixed> $scan     Unused.
	 * @return array<string,mixed>
	 */
	public function batch( int $after, float $deadline, array $scan ): array {
		unset( $after, $deadline, $scan );
		$refs = array();
		foreach ( self::$ids as $id ) {
			$refs[] = array(
				'media_id'  => $id,
				'type'      => 'post',
				'source_id' => 1,
				'label'     => 'Post',
			);
		}
		$labels = array();
		for ( $i = 0; $i < self::$unreadable; $i++ ) {
			$labels[] = 'Post ' . $i;
		}
		return array(
			'next'       => 1,
			'done'       => 1,
			'finished'   => true,
			'refs'       => $refs,
			'unreadable' => $labels,
		);
	}
}
