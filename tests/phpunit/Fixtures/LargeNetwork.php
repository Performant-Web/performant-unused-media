<?php
/**
 * A network of many subsites with no media (SPEC §10 v0.2): the network page and the runner at scale.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests\Fixtures;

/**
 * Creates the subsites in build(); clean() deletes them together with their tables.
 */
final class LargeNetwork {

	/**
	 * Queries the network page makes besides its per-site ones: the site count, the site list, the user
	 * and capability reads, and the options the table header reads. NetworkScreenTest uses it too.
	 */
	public const FIXED_OVERHEAD = 25;

	/**
	 * Blog IDs this fixture created.
	 *
	 * @var int[]
	 */
	private array $ids = array();

	/**
	 * Create the subsites.
	 *
	 * @param \WP_UnitTest_Factory $factory Test factory.
	 * @param int                  $sites   Subsites to create.
	 */
	public function build( \WP_UnitTest_Factory $factory, int $sites ): void {
		for ( $i = 0; $i < $sites; $i++ ) {
			$this->ids[] = (int) $factory->blog->create();
		}
	}

	/**
	 * Blog IDs this fixture created.
	 *
	 * @return int[]
	 */
	public function ids(): array {
		return $this->ids;
	}

	/**
	 * Delete the subsites and drop their tables. wp_delete_site() drops every table with the site's prefix,
	 * so the plugin's per-site tables go with them.
	 */
	public function clean(): void {
		foreach ( $this->ids as $id ) {
			wp_delete_site( $id );
		}
		$this->ids = array();
	}
}
