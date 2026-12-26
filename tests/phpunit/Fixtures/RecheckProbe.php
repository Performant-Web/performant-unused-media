<?php
/**
 * A source that counts re-check calls, for the budget test.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests\Fixtures;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;

/**
 * Finds nothing. Holder must never ask it once the budget is spent.
 */
class RecheckProbe {

	/**
	 * How many times recheck() was called.
	 *
	 * @var int
	 */
	public static int $calls = 0;

	/**
	 * Keep the parts.
	 *
	 * @param Index $index Index.
	 * @param Store $store Store.
	 */
	public function __construct( Index $index, Store $store ) {
		unset( $index, $store );
	}

	/**
	 * Counts the call and finds nothing.
	 *
	 * @param int[] $media_ids Media IDs.
	 * @return array{refs:array<int,array<string,mixed>>, unreadable:string[]}
	 */
	public function recheck( array $media_ids ): array {
		unset( $media_ids );
		++self::$calls;
		return array(
			'refs'       => array(),
			'unreadable' => array(),
		);
	}
}
