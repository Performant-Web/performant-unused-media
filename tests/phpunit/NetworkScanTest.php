<?php
/**
 * The network scan: every subsite one at a time, in its own context (SPEC F11).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Admin\NetworkScreen;
use Performant\UnusedMedia\Api;
use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Scan\Classifier;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Tests\Fixtures\HoldCase;
use Performant\UnusedMedia\Tests\Fixtures\NetworkScanProbe;
use WP_REST_Request;

require_once __DIR__ . '/Fixtures/HoldCase.php';
require_once __DIR__ . '/Fixtures/NetworkScanProbe.php';

/**
 * Network scan runner, routes and the single-site absence of both.
 */
class NetworkScanTest extends HoldCase {

	/**
	 * Sites this test created; their tables are dropped in tear_down.
	 *
	 * @var int[]
	 */
	private array $sites = array();

	public function set_up() {
		parent::set_up();
		NetworkScanProbe::$order   = array();
		NetworkScanProbe::$overlap = array();
		NetworkScanProbe::$fail_on = 0;
		NetworkScanProbe::$refs    = array();
		delete_site_option( NetworkScreen::OPTION );
	}

	public function tear_down() {
		while ( function_exists( 'ms_is_switched' ) && ms_is_switched() ) {
			restore_current_blog();
		}
		global $wpdb;
		foreach ( $this->sites as $site ) {
			foreach ( Lifecycle::TABLES as $short ) {
				$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->get_blog_prefix( $site ) . 'perfum_' . $short ); // phpcs:ignore WordPress.DB
			}
		}
		$this->sites = array();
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
		$this->boot_routes();
	}

	/**
	 * A fresh REST server with the routes of the current network state.
	 */
	private function boot_routes(): void {
		$this->server              = new \WP_REST_Server();
		$GLOBALS['wp_rest_server'] = $this->server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		remove_all_actions( 'rest_api_init' );
		( new Api( new Planner() ) )->register();
		do_action( 'rest_api_init', $this->server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
	}

	private function network_planner(): Planner {
		$map     = array(
			'probe'    => NetworkScanProbe::class,
			'classify' => Classifier::class,
		);
		$planner = new Planner( $map );
		$planner->register( 30 );
		return $planner;
	}

	/**
	 * A subsite with the plugin's tables and one attachment. Returns the blog ID.
	 *
	 * @param string $title Attachment title.
	 */
	private function site( string $title ): int {
		$site          = self::factory()->blog->create();
		$this->sites[] = $site;
		switch_to_blog( $site );
		Lifecycle::activate();
		remove_filter( 'get_attached_file', array( $this, 'attached_file' ), 10 );
		add_filter( 'get_attached_file', array( $this, 'attached_file' ), 10, 2 );
		NetworkScanProbe::$refs[ $site ] = $this->media( 1, $title );
		restore_current_blog();
		return $site;
	}

	/**
	 * Step until the network scan is no longer running.
	 *
	 * @param NetworkScreen $screen Runner.
	 * @param int           $max    Step limit.
	 */
	private function run_all( NetworkScreen $screen, int $max = 400 ): void {
		for ( $i = 0; $i < $max; $i++ ) {
			if ( 'running' !== NetworkScreen::state()['state'] ) {
				break;
			}
			$screen->step();
		}
		$this->assertSame( 'done', NetworkScreen::state()['state'] );
	}

	private function as_site_admin(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
	}

	private function request( string $method, string $path, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/performant-unused-media/v1' . $path );
		$request->set_query_params( $params );
		return $this->server->dispatch( $request );
	}

	private function super_admin(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $user );
		wp_set_current_user( $user );
	}

	public function test_sites_scan_one_at_a_time_in_order_each_with_its_own_results(): void {
		$this->multisite();
		$a = $this->site( 'Alpha' );
		$b = $this->site( 'Beta' );
		$c = $this->site( 'Gamma' );
		$this->super_admin();
		$planner = $this->network_planner();
		$screen  = new NetworkScreen( $planner );

		$this->assertSame( 'running', $screen->start()['state'] );
		$this->run_all( $screen );

		$all      = get_sites(
			array(
				'fields'  => 'ids',
				'number'  => 0,
				'orderby' => 'id',
				'order'   => 'ASC',
			)
		);
		$expected = array_map( 'intval', $all );
		$this->assertSame( array( $a, $b, $c ), array_slice( $expected, -3 ) );
		$this->assertSame( $expected, NetworkScanProbe::$order );
		$this->assertSame( array(), NetworkScanProbe::$overlap );
		foreach ( $expected as $id ) {
			$this->assertSame( 'done', NetworkScreen::state()['sites'][ $id ]['state'] );
			switch_to_blog( $id );
			$last = $planner->last();
			$this->assertNotNull( $last );
			restore_current_blog();
		}
		$this->assertSame( 0, count( NetworkScreen::state()['queue'] ) );
	}

	public function test_a_failing_site_is_recorded_and_the_others_finish(): void {
		$this->multisite();
		$a = $this->site( 'Alpha' );
		$b = $this->site( 'Beta' );
		$this->super_admin();
		NetworkScanProbe::$fail_on = $a;
		$screen                    = new NetworkScreen( $this->network_planner() );
		$screen->start();
		$this->run_all( $screen );

		$sites = NetworkScreen::state()['sites'];
		$this->assertSame( 'failed', $sites[ $a ]['state'] );
		$this->assertStringContainsString( 'Source broke on ' . $a, $sites[ $a ]['error'] );
		$this->assertSame( 'done', $sites[ $b ]['state'] );
		$this->assertSame( 'done', $sites[1]['state'] );
	}

	public function test_a_site_deleted_between_steps_is_gone(): void {
		$this->multisite();
		$a = $this->site( 'Alpha' );
		$b = $this->site( 'Beta' );
		$this->super_admin();
		$screen = new NetworkScreen( $this->network_planner() );
		$screen->start();
		$screen->step();
		update_blog_status( $a, 'deleted', 1 );
		$this->run_all( $screen );

		$sites = NetworkScreen::state()['sites'];
		$this->assertSame( 'gone', $sites[ $a ]['state'] );
		$this->assertSame( 'This site was deleted during the network scan.', $sites[ $a ]['error'] );
		$this->assertSame( 'done', $sites[ $b ]['state'] );
		$this->assertSame( 'done', $sites[1]['state'] );
	}

	public function test_starting_while_running_is_409_and_site_admins_get_403(): void {
		$this->multisite();
		$this->site( 'Alpha' );
		$this->super_admin();
		$this->assertSame( 202, $this->request( 'POST', '/network/scan' )->get_status() );
		$this->assertSame( 409, $this->request( 'POST', '/network/scan' )->get_status() );
		$this->assertSame( 'perfum_network_running', $this->request( 'POST', '/network/scan' )->get_data()['code'] );

		$this->as_site_admin();
		$this->assertSame( 403, $this->request( 'POST', '/network/scan' )->get_status() );
		$this->assertSame( 403, $this->request( 'GET', '/network/status' )->get_status() );
	}

	public function test_status_pages_twenty_sites_in_blog_order(): void {
		$this->multisite();
		for ( $i = 0; $i < 22; $i++ ) {
			$this->sites[] = self::factory()->blog->create();
		}
		$this->super_admin();
		$one = $this->request( 'GET', '/network/status' )->get_data();
		$two = $this->request( 'GET', '/network/status', array( 'page' => 2 ) )->get_data();
		$this->assertCount( 20, $one['sites'] );
		$this->assertSame( 1, $one['page'] );
		$this->assertGreaterThanOrEqual( 2, $one['pages'] );
		$ids    = array_merge( array_column( $one['sites'], 'id' ), array_column( $two['sites'], 'id' ) );
		$sorted = $ids;
		sort( $sorted );
		$this->assertSame( $sorted, $ids );
		$this->assertSame( 'not_scanned', $one['sites'][0]['state'] );
		$this->assertNotEmpty( $two['sites'] );
	}

	public function test_a_single_site_has_no_network_routes_or_step(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only.' );
		}
		$this->assertSame( 404, $this->request( 'POST', '/network/scan' )->get_status() );
		$this->assertSame( 404, $this->request( 'GET', '/network/status' )->get_status() );
		$this->assertFalse( has_action( NetworkScreen::HOOK ) );
	}
}
