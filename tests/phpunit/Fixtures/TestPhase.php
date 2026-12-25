<?php
/**
 * A scan phase for the Planner tests.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests\Fixtures;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;

/**
 * Follows the phase contract: refers to every file after the cursor, 100 at a time, and stops at the deadline.
 */
class TestPhase {

	/**
	 * Unreadable labels returned by the first batch.
	 *
	 * @var int
	 */
	public static int $unreadable = 25;

	/**
	 * The media index.
	 *
	 * @var Index
	 */
	private Index $index;

	/**
	 * Keep the index.
	 *
	 * @param Index $index Index.
	 * @param Store $store Store.
	 */
	public function __construct( Index $index, Store $store ) {
		unset( $store );
		$this->index = $index;
	}

	/**
	 * Media entries.
	 */
	public function total(): int {
		return $this->index->count();
	}

	/**
	 * One batch.
	 *
	 * @param int                 $after    Cursor.
	 * @param float               $deadline Stop after this time.
	 * @param array<string,mixed> $scan     Scan data.
	 * @return array<string,mixed>
	 */
	public function batch( int $after, float $deadline, array $scan ): array {
		unset( $scan );
		$entries = $this->index->entries( $after, 100 );
		$refs    = array();
		$next    = $after;
		foreach ( $entries as $entry ) {
			if ( microtime( true ) > $deadline && $refs ) {
				break;
			}
			$refs[] = array(
				'media_id'  => $entry['id'],
				'type'      => 'post',
				'source_id' => 1,
				'label'     => 'Post',
			);
			$next   = $entry['id'];
		}
		$labels = array();
		for ( $i = 0; 0 === $after && $i < self::$unreadable; $i++ ) {
			$labels[] = 'Post ' . $i;
		}
		return array(
			'next'       => $next,
			'done'       => count( $refs ),
			'finished'   => count( $entries ) < 100 && count( $refs ) === count( $entries ),
			'refs'       => $refs,
			'unreadable' => $labels,
			'data'       => array( 'builders' => array( 'test' ) ),
		);
	}
}
