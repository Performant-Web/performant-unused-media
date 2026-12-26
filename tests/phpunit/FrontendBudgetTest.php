<?php
/**
 * SPEC §12 Must never 8: no asset and no query of ours on a front-end page.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Tests\Fixtures\HoldCase;

require_once __DIR__ . '/Fixtures/HoldCase.php';

/**
 * A front-end request after a scan and a hold.
 */
class FrontendBudgetTest extends HoldCase {

	public function test_front_end_loads_no_asset_and_runs_no_query_of_ours(): void {
		$ids = $this->media( 3 );
		$this->scan();
		$this->call( '/hold', $ids );
		wp_set_current_user( 0 );

		$seen = array();
		$log  = static function ( $sql ) use ( &$seen ) {
			if ( false !== stripos( $sql, 'perfum_' ) ) {
				$seen[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $log );
		$this->go_to( home_url( '/' ) );
		do_action( 'wp_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		ob_start();
		do_action( 'wp_head' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		do_action( 'wp_footer' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		ob_end_clean();
		remove_filter( 'query', $log );

		$this->assertSame( array(), $seen );
		foreach ( array( wp_scripts(), wp_styles() ) as $deps ) {
			foreach ( array_merge( array_keys( $deps->registered ), $deps->queue ) as $handle ) {
				$this->assertStringStartsNotWith( 'perfum', (string) $handle );
			}
		}
	}
}
