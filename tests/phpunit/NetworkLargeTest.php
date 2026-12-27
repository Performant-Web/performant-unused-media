<?php
/**
 * The network page and the network runner on a 500-subsite network (SPEC §10 v0.2, P3, P15).
 *
 * Run in the dev stack's multisite with bin/check --large (phpunit.xml.dist leaves the group out).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Admin\NetworkScreen;
use Performant\UnusedMedia\Api;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Tests\Fixtures\LargeNetwork;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/LargeNetwork.php';

/**
 * Query budget of the network page at both ends of 500 sites, and the runner's one-at-a-time start.
 *
 * @group large
 */
class NetworkLargeTest extends WP_UnitTestCase {

	/** Subsites the fixture creates, on top of the main site. */
	private const SITES = 500;

	/**
	 * The subsites of this test; removed in tear_down.
	 *
	 * @var LargeNetwork
	 */
	private LargeNetwork $network;

	/**
	 * REST server with the plugin's routes.
	 *
	 * @var WP_REST_Server
	 */
	private WP_REST_Server $server;

	public function set_up() {
		parent::set_up();
		delete_site_option( NetworkScreen::OPTION );
		$this->network = new LargeNetwork();
	}

	public function tear_down() {
		while ( function_exists( 'ms_is_switched' ) && ms_is_switched() ) {
			restore_current_blog();
		}
		$this->network->clean();
		unset( $_GET['paged'] );
		delete_site_option( NetworkScreen::OPTION );
		delete_site_option( 'active_sitewide_plugins' );
		NetworkScreen::unschedule();
		parent::tear_down();
	}

	private function multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( PERFUM_FILE ) => time() ) );
	}

	private function super_admin(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $user );
		wp_set_current_user( $user );
	}

	/**
	 * A fresh REST server with the routes of the current network state.
	 */
	private function boot_routes(): void {
		$this->server              = new WP_REST_Server();
		$GLOBALS['wp_rest_server'] = $this->server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		remove_all_actions( 'rest_api_init' );
		( new Api( new Planner() ) )->register();
		do_action( 'rest_api_init', $this->server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
	}

	/**
	 * Render the page at a given number.
	 *
	 * @param int $paged Page, from 1.
	 */
	private function page( int $paged ): string {
		$_GET['paged'] = (string) $paged;
		$level         = ob_get_level();
		ob_start();
		try {
			( new NetworkScreen( new Planner() ) )->render();
			return (string) ob_get_contents();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	/**
	 * Rows in the table body of a rendered page.
	 *
	 * @param string $html Page markup.
	 */
	private function rows_listed( string $html ): int {
		$start = strpos( $html, '<tbody' );
		$end   = strpos( $html, '</tbody>', (int) $start );
		if ( false === $start || false === $end ) {
			return 0;
		}
		return substr_count( substr( $html, $start, $end - $start ), '<tr' );
	}

	/**
	 * Every live site's ID, in the order the runner queues them.
	 *
	 * @return int[]
	 */
	private function live_ids(): array {
		return array_map(
			'intval',
			get_sites(
				array(
					'fields'   => 'ids',
					'number'   => 0,
					'deleted'  => 0,
					'archived' => 0,
					'spam'     => 0,
					'orderby'  => 'id',
					'order'    => 'ASC',
				)
			)
		);
	}

	/**
	 * The sites whose scan job is running right now.
	 *
	 * @param int[] $ids Sites to look at.
	 * @return int[]
	 */
	private function running_jobs( array $ids ): array {
		$planner = new Planner();
		$running = array();
		foreach ( $ids as $id ) {
			switch_to_blog( $id );
			try {
				if ( 'running' === $planner->status()['state'] ) {
					$running[] = $id;
				}
			} finally {
				restore_current_blog();
			}
		}
		return $running;
	}

	public function test_the_page_stays_inside_the_query_budget_at_page_1_and_page_25(): void {
		$this->multisite();
		$this->super_admin();
		$built = microtime( true );
		$this->network->build( self::factory(), self::SITES );
		fwrite( STDERR, sprintf( "\n500-subsite fixture built in %.1f s\n", microtime( true ) - $built ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		$budget = 3 * NetworkScreen::PER_PAGE + LargeNetwork::FIXED_OVERHEAD;
		foreach ( array( 1, 25 ) as $paged ) {
			$this->page( $paged ); // Warm the caches the page fills once, as on a real visit.
			$before  = get_num_queries();
			$started = microtime( true );
			$html    = $this->page( $paged );
			$used    = get_num_queries() - $before;
			fwrite( STDERR, sprintf( "page %d: %d queries, %.2f s\n", $paged, $used, microtime( true ) - $started ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$this->assertSame( NetworkScreen::PER_PAGE, $this->rows_listed( $html ), "Page $paged must list a full page of sites." );
			$this->assertLessThanOrEqual( $budget, $used, "Page $paged is over the query budget." );
		}
	}

	public function test_a_network_scan_start_queues_every_site_and_starts_none_in_the_request(): void {
		$this->multisite();
		$this->super_admin();
		$this->network->build( self::factory(), self::SITES );
		$this->boot_routes();
		$ids = $this->live_ids();

		$response = $this->server->dispatch( new WP_REST_Request( 'POST', '/performant-unused-media/v1/network/scan' ) );

		$this->assertSame( 202, $response->get_status() );
		$state = NetworkScreen::state();
		$this->assertSame( 'running', $state['state'] );
		$this->assertSame( $ids, array_map( 'intval', $state['queue'] ) );
		$this->assertGreaterThanOrEqual( self::SITES, count( $state['queue'] ) );
		$this->assertNull( $state['current'], 'No subsite is current until the first step.' );
		$this->assertSame( array(), $state['sites'] );
		$this->assertSame( array(), $this->running_jobs( $ids ), 'The request must not start any subsite scan.' );
	}

	public function test_one_step_runs_exactly_one_subsite(): void {
		$this->multisite();
		$this->super_admin();
		$this->network->build( self::factory(), self::SITES );
		$ids    = $this->live_ids();
		$screen = new NetworkScreen( new Planner() );
		$screen->start();

		$screen->step();

		$first = min( $ids );
		$state = NetworkScreen::state();
		$this->assertSame( 'running', $state['state'] );
		$jobs = $this->running_jobs( $ids );
		if ( null !== $state['current'] ) {
			$this->assertSame( $first, (int) $state['current'], 'The lowest live site goes first.' );
			$this->assertSame( array( $first ), $jobs, 'Exactly one subsite is scanning after one step.' );
			return;
		}
		// Subsites have no media, so the first scan may finish inside one step: the next site must not have started.
		$this->assertArrayHasKey( $first, $state['sites'], 'The first site is done.' );
		$this->assertSame( array(), $jobs );
		$this->assertCount( 1, $state['sites'] );
		$screen->step();
		$state  = NetworkScreen::state();
		$second = $ids[1];
		$this->assertTrue( null === $state['current'] || $second === (int) $state['current'] );
		$this->assertSame( array(), array_diff( $this->running_jobs( $ids ), array( $second ) ), 'Only the next site may have a job.' );
	}
}
