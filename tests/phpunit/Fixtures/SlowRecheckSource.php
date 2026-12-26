<?php
/**
 * A source whose re-check runs past Holder's budget, for the budget test.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests\Fixtures;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;

/**
 * Finds nothing, but takes a little longer than the 4-second re-check budget.
 */
class SlowRecheckSource {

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
	 * No references, after a sleep just over the budget.
	 *
	 * @param int[] $media_ids Media IDs.
	 * @return array{refs:array<int,array<string,mixed>>, unreadable:string[]}
	 */
	public function recheck( array $media_ids ): array {
		unset( $media_ids );
		usleep( 4200000 ); // Just past Holder's 4-second budget; the budget test needs the overrun.
		return array(
			'refs'       => array(),
			'unreadable' => array(),
		);
	}
}
