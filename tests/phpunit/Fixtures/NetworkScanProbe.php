<?php
/**
 * A scan source for the network scan tests.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests\Fixtures;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Core\Jobs;

/**
 * A scan source that records which site it ran on.
 */
class NetworkScanProbe {

	/**
	 * Blog IDs in the order their first batch ran
	 *
	 * @var int[]
	 */
	public static array $order = array();

	/**
	 * Blogs that started while an earlier one was not done
	 *
	 * @var int[]
	 */
	public static array $overlap = array();

	/**
	 * Every batch, in the order it ran, as blog IDs
	 *
	 * @var int[]
	 */
	public static array $trace = array();

	/**
	 * Batches run so far, per blog
	 *
	 * @var array<int,int>
	 */
	public static array $calls = array();

	/**
	 * Blog whose source throws
	 *
	 * @var int
	 */
	public static int $fail_on = 0;

	/**
	 * Media a blog refers to
	 *
	 * @var array<int,int[]>
	 */
	public static array $refs = array();

	/**
	 * Unused.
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
	 * Record the site, then answer.
	 *
	 * @throws \RuntimeException On the blog set to fail.
	 *
	 * @param int                 $after    Cursor.
	 * @param float               $deadline Unused.
	 * @param array<string,mixed> $scan     Unused.
	 * @return array<string,mixed>
	 */
	public function batch( int $after, float $deadline, array $scan ): array {
		unset( $after, $deadline, $scan );
		$blog                 = get_current_blog_id();
		self::$trace[]        = $blog;
		$calls                = ( self::$calls[ $blog ] ?? 0 ) + 1;
		self::$calls[ $blog ] = $calls;
		// Two batches per blog: the runner must stay on this blog until its job is done.
		if ( ! in_array( $blog, self::$order, true ) ) {
			foreach ( self::$order as $earlier ) {
				switch_to_blog( $earlier );
				if ( 'done' !== Jobs::status( 'scan' )['state'] ) {
					self::$overlap[] = $blog;
				}
				restore_current_blog();
			}
			self::$order[] = $blog;
		}
		if ( self::$fail_on === $blog ) {
			throw new \RuntimeException( 'Source broke on ' . (int) $blog ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		$refs = array();
		foreach ( self::$refs[ $blog ] ?? array() as $id ) {
			$refs[] = array(
				'media_id'  => $id,
				'type'      => 'post',
				'source_id' => 1,
				'label'     => 'Post',
			);
		}
		return array(
			'next'       => 1,
			'done'       => 1,
			'finished'   => $calls >= 2,
			'refs'       => $refs,
			'unreadable' => array(),
		);
	}
}
