<?php
/**
 * Api: the orphan routes, and no route that acts on a listed file (SPEC F9).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Api;
use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Orphans\Finder;
use Performant\UnusedMedia\Scan\Planner;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Dispatches through WP_REST_Server, as the screen does.
 */
class OrphanApiTest extends WP_UnitTestCase {

	/**
	 * Server.
	 *
	 * @var \WP_REST_Server
	 */
	private $server;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( Lifecycle::verify() ) {
			Lifecycle::install();
		}
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'orphans' ) ); // phpcs:ignore WordPress.DB
		delete_option( 'perfum_orphans' );
		Jobs::unschedule( 'orphans' );
		$planner = new Planner( array() );
		$planner->register();
		( new Finder() )->register();
		$this->server              = new \WP_REST_Server();
		$GLOBALS['wp_rest_server'] = $this->server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		remove_all_actions( 'rest_api_init' );
		( new Api( $planner ) )->register();
		do_action( 'rest_api_init', $this->server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		Jobs::unschedule( 'orphans' );
		delete_option( 'perfum_orphans' );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		parent::tear_down();
	}

	private function call( string $method, string $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/performant-unused-media/v1' . $route );
		$request->set_query_params( $params );
		return $this->server->dispatch( $request );
	}

	private function seed( int $count, int $scan_id = 7 ): void {
		global $wpdb;
		$table = Lifecycle::table( 'orphans' );
		for ( $i = 1; $i <= $count; $i++ ) {
			$state = 0 === $i % 3 ? 'referenced' : ( 1 === $i % 3 ? 'unreferenced' : 'cant_tell' );
			$wpdb->insert( // phpcs:ignore WordPress.DB
				$table,
				array(
					'scan_id'      => $scan_id,
					'path'         => sprintf( '2024/05/f%03d.png', $i ),
					'size'         => 1000 + ( $i % 10 ),
					'modified'     => '2024-05-01 10:00:00',
					'state'        => $state,
					'cause'        => '',
					'places'       => 'referenced' === $state ? '["Post: Hello"]' : '[]',
					'places_count' => 'referenced' === $state ? 1 : 0,
				)
			);
		}
		update_option(
			'perfum_orphans',
			array(
				'state' => 'done',
				'data'  => array(
					'scan_id' => $scan_id,
					'phase'   => 'done',
				),
			),
			false
		);
	}

	public function test_start_is_cheap_and_second_start_conflicts() {
		global $wpdb;
		$seen = array();
		$log  = static function ( $sql ) use ( &$seen ) {
			$seen[] = $sql;
			return $sql;
		};
		add_filter( 'query', $log );
		$response = $this->call( 'POST', '/orphans/scan' );
		remove_filter( 'query', $log );
		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( 'running', $response->get_data()['state'] );
		$this->assertLessThanOrEqual( 5, count( $seen ), implode( "\n", $seen ) );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table( 'orphans' ) ) ); // phpcs:ignore WordPress.DB

		$again = $this->call( 'POST', '/orphans/scan' );
		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( 'perfum_orphans_running', $again->get_data()['code'] );
	}

	public function test_cancel_and_resume_statuses() {
		$this->assertSame( 409, $this->call( 'POST', '/orphans/scan', array( 'action' => 'cancel' ) )->get_status() );
		$not_failed = $this->call( 'POST', '/orphans/scan', array( 'action' => 'resume' ) );
		$this->assertSame( 409, $not_failed->get_status() );
		$this->assertSame( 'perfum_orphans_not_failed', $not_failed->get_data()['code'] );

		$this->call( 'POST', '/orphans/scan' );
		$this->assertSame( 200, $this->call( 'POST', '/orphans/scan', array( 'action' => 'cancel' ) )->get_status() );

		$state          = get_option( 'perfum_orphans' );
		$state['state'] = 'failed';
		update_option( 'perfum_orphans', $state, false );
		$this->assertSame( 202, $this->call( 'POST', '/orphans/scan', array( 'action' => 'resume' ) )->get_status() );
	}

	public function test_resume_refuses_a_cancelled_listing_and_a_new_start_begins_again() {
		$this->call( 'POST', '/orphans/scan' );
		$this->assertSame( 200, $this->call( 'POST', '/orphans/scan', array( 'action' => 'cancel' ) )->get_status() );

		// The next batch turns 'cancelling' into 'cancelled' (Jobs::step); no batch runs here, so set it directly.
		$state          = get_option( 'perfum_orphans' );
		$state['state'] = 'cancelled';
		update_option( 'perfum_orphans', $state, false );

		$resume = $this->call( 'POST', '/orphans/scan', array( 'action' => 'resume' ) );
		$this->assertSame( 409, $resume->get_status() );
		$this->assertSame( 'perfum_orphans_not_failed', $resume->get_data()['code'] );

		$this->assertSame( 202, $this->call( 'POST', '/orphans/scan' )->get_status() );
	}

	public function test_both_routes_need_manage_options() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		wp_get_current_user()->add_cap( 'upload_files' );
		$this->assertSame( 403, $this->call( 'POST', '/orphans/scan' )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/orphans' )->get_status() );
		wp_set_current_user( 0 );
		$this->assertContains( $this->call( 'GET', '/orphans' )->get_status(), array( 401, 403 ) );
	}

	public function test_list_pages_by_size_then_path_and_stays_cheap() {
		$this->seed( 120 );
		$seen = array();
		$log  = static function ( $sql ) use ( &$seen ) {
			$seen[] = $sql;
			return $sql;
		};
		add_filter( 'query', $log );
		$data = $this->call( 'GET', '/orphans' )->get_data();
		remove_filter( 'query', $log );
		$this->assertLessThanOrEqual( 10, count( $seen ), implode( "\n", $seen ) );
		$this->assertCount( 50, $data['items'] );
		$this->assertSame( 3, $data['pages'] );
		$this->assertSame( 120, $data['counts']['all'] );
		$this->assertSame( 40, $data['counts']['referenced'] );
		$this->assertSame( 'done', $data['job']['state'] );
		$this->assertSame( 12 * array_sum( range( 1000, 1009 ) ), $data['bytes'] );
		$this->assertSame( 1009, $data['items'][0]['size'] );
		$this->assertSame( '2024/05/f009.png', $data['items'][0]['path'] );
		$this->assertSame( '2024-05-01T10:00:00+00:00', $data['items'][0]['modified'] );
		$this->assertStringEndsWith( '/2024/05/f009.png', $data['items'][0]['url'] );
		$sizes  = array_column( $data['items'], 'size' );
		$sorted = $sizes;
		rsort( $sorted );
		$this->assertSame( $sorted, $sizes );

		$page3 = $this->call( 'GET', '/orphans', array( 'page' => 3 ) )->get_data();
		$this->assertCount( 20, $page3['items'] );
	}

	public function test_list_filters_by_state() {
		$this->seed( 30 );
		$data = $this->call( 'GET', '/orphans', array( 'state' => 'referenced' ) )->get_data();
		$this->assertCount( 10, $data['items'] );
		foreach ( $data['items'] as $item ) {
			$this->assertSame( 'referenced', $item['state'] );
			$this->assertSame( array( 'Post: Hello' ), $item['places'] );
			$this->assertSame( 1, $item['places_count'] );
		}
		$this->assertSame( 30, $data['counts']['all'] );
		$this->assertSame( 400, $this->call( 'GET', '/orphans', array( 'state' => 'nope' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'GET', '/orphans', array( 'page' => 0 ) )->get_status() );
	}

	public function test_no_listing_yet_is_idle_with_zero_counts() {
		$data = $this->call( 'GET', '/orphans' )->get_data();
		$this->assertSame( 'idle', $data['job']['state'] );
		$this->assertSame( array(), $data['items'] );
		$this->assertSame( 0, $data['counts']['all'] );
		$this->assertSame( 0, $data['bytes'] );
	}

	public function test_no_route_takes_a_file_path_and_actions_refuse_one() {
		foreach ( $this->server->get_routes( 'performant-unused-media/v1' ) as $route => $handlers ) {
			foreach ( $handlers as $handler ) {
				$args = array_keys( $handler['args'] ?? array() );
				$this->assertSame( array(), array_intersect( $args, array( 'path', 'paths', 'file' ) ), $route );
			}
		}
		$dir = wp_get_upload_dir()['basedir'] . '/2024/05';
		wp_mkdir_p( $dir );
		$file = $dir . '/f001.png';
		file_put_contents( $file, 'orphan' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$hash = md5_file( $file );
		$this->seed( 1 );
		foreach ( array( '/hold', '/restore', '/delete' ) as $route ) {
			$response = $this->call( 'POST', $route, array( 'path' => '2024/05/f001.png' ) );
			$this->assertSame( 400, $response->get_status(), $route );
		}
		$this->assertSame( $hash, md5_file( $file ) );
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
}
