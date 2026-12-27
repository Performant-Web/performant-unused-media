<?php
/**
 * Api: the scan, status and items routes.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Api;
use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Planner;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Dispatches through WP_REST_Server, as the screen does.
 */
class ApiTest extends WP_UnitTestCase {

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
		foreach ( Lifecycle::TABLES as $short ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $short ) ); // phpcs:ignore WordPress.DB
		}
		delete_option( 'perfum_scan' );
		delete_option( 'perfum_lock_scan' );
		Jobs::unschedule( 'scan' );
		$planner = new Planner( array() );
		$planner->register();
		$this->server              = new \WP_REST_Server();
		$GLOBALS['wp_rest_server'] = $this->server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		remove_all_actions( 'rest_api_init' );
		( new Api( $planner ) )->register();
		do_action( 'rest_api_init', $this->server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		Jobs::unschedule( 'scan' );
		delete_option( 'perfum_scan' );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		parent::tear_down();
	}

	private function call( string $method, string $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/performant-unused-media/v1' . $route );
		$request->set_query_params( $params );
		return $this->server->dispatch( $request );
	}

	private function run_scan(): void {
		$this->call( 'POST', '/scan' );
		$steps = 0;
		while ( $steps++ < 100 && 'running' === Jobs::status( 'scan' )['state'] ) {
			Jobs::run_step( 'scan' );
		}
	}

	public function test_start_is_cheap_and_second_start_conflicts() {
		global $wpdb;
		$seen = array();
		$log  = static function ( $sql ) use ( &$seen ) {
			$seen[] = $sql;
			return $sql;
		};
		add_filter( 'query', $log );
		$before = $wpdb->num_queries;
		$res    = $this->call( 'POST', '/scan' );
		remove_filter( 'query', $log );
		$this->assertLessThanOrEqual( 5, $wpdb->num_queries - $before, implode( "\n", $seen ) );
		$this->assertSame( 202, $res->get_status() );
		$this->assertSame( 'running', $res->get_data()['state'] );
		$again = $this->call( 'POST', '/scan' );
		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( 'perfum_job_running', $again->get_data()['code'] );
	}

	public function test_cancel_and_resume_need_the_right_state() {
		$this->assertSame( 409, $this->call( 'POST', '/scan/cancel' )->get_status() );
		$this->call( 'POST', '/scan' );
		$this->assertSame( 409, $this->call( 'POST', '/scan/resume' )->get_status() );
		$this->assertSame( 202, $this->call( 'POST', '/scan/cancel' )->get_status() );

		$state          = get_option( 'perfum_scan' );
		$state['state'] = 'failed';
		update_option( 'perfum_scan', $state, false );
		$res = $this->call( 'POST', '/scan/resume' );
		$this->assertSame( 202, $res->get_status() );
		$this->assertSame( 'running', $res->get_data()['state'] );
	}

	public function test_permissions() {
		$routes = array(
			array( 'POST', '/scan' ),
			array( 'POST', '/scan/cancel' ),
			array( 'POST', '/scan/resume' ),
			array( 'GET', '/status' ),
			array( 'GET', '/items' ),
		);
		$users  = array(
			self::factory()->user->create( array( 'role' => 'editor' ) ),
			self::factory()->user->create( array( 'role' => 'author' ) ),
			0,
		);
		foreach ( $users as $user ) {
			wp_set_current_user( $user );
			foreach ( $routes as $r ) {
				$this->assertSame( $user ? 403 : 401, $this->call( $r[0], $r[1] )->get_status(), "$r[0] $r[1] as $user" );
			}
		}
	}

	public function test_missing_tables_is_a_500() {
		$hide = static function ( $sql ) {
			return 0 === strpos( $sql, 'SHOW TABLES' ) ? "SHOW TABLES LIKE '%perfum\\_evidence'" : $sql;
		};
		add_filter( 'query', $hide );
		$res = $this->call( 'POST', '/scan' );
		remove_filter( 'query', $hide );
		$this->assertSame( 500, $res->get_status() );
		$this->assertSame( 'perfum_tables_missing', $res->get_data()['code'] );
		$this->assertStringContainsString( 'results', $res->get_data()['message'] );
	}

	public function test_status_body() {
		$data = $this->call( 'GET', '/status' )->get_data();
		$this->assertSame( 'idle', $data['state'] );
		$this->assertNull( $data['last'] );
	}

	public function test_items_before_any_scan() {
		$data = $this->call( 'GET', '/items' )->get_data();
		$this->assertNull( $data['scan'] );
		$this->assertSame( array(), $data['items'] );
		$this->assertSame( 0, $data['counts']['all'] );
	}

	public function test_items_pages_and_validation() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'attachment'" ); // phpcs:ignore WordPress.DB
		for ( $i = 0; $i < 120; $i++ ) {
			self::factory()->attachment->create();
		}
		$this->run_scan();
		$data = $this->call( 'GET', '/items', array( 'page' => 2 ) )->get_data();
		$this->assertCount( 50, $data['items'] );
		$this->assertSame( 3, $data['pages'] );
		$this->assertSame( 120, $data['total'] );
		$this->assertSame( 120, $data['counts']['all'] );
		$prev = null;
		foreach ( $data['items'] as $item ) {
			if ( $prev ) {
				$this->assertTrue( $prev['size'] > $item['size'] || ( $prev['size'] === $item['size'] && $prev['id'] < $item['id'] ) );
			}
			$prev = $item;
		}
		$this->assertSame( 400, $this->call( 'GET', '/items', array( 'state' => 'evil' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'GET', '/items', array( 'page' => 0 ) )->get_status() );
	}

	public function test_format_item_links_and_causes() {
		$post = self::factory()->post->create();
		$att  = self::factory()->attachment->create();
		$row  = array(
			'media_id'       => $att,
			'state'          => 'used',
			'size'           => 10,
			'cause'          => '',
			'evidence_count' => 3,
		);
		$item = Api::format_item(
			$row,
			array(
				array(
					'type'      => 'content',
					'source_id' => $post,
					'label'     => 'A post',
				),
				array(
					'type'      => 'widget',
					'source_id' => 0,
					'label'     => 'W',
				),
				array(
					'type'      => 'declared',
					'source_id' => 0,
					'label'     => 'D',
				),
			)
		);
		$this->assertStringContainsString( 'post=' . $post, $item['places'][0]['edit_link'] );
		$this->assertStringContainsString( 'widgets.php', $item['places'][1]['edit_link'] );
		$this->assertNull( $item['places'][2]['edit_link'] );
		$this->assertSame( 3, $item['places_count'] );

		update_option(
			'perfum_scan',
			array(
				'data' => array(
					'last' => array(
						'builders'         => array( 'Elementor' ),
						'unreadable_count' => 7,
					),
				),
			),
			false
		);
		foreach ( array( 'incomplete', 'missing_file', 'builder', 'unreadable' ) as $cause ) {
			$text = Api::format_item( array_merge( $row, array( 'cause' => $cause ) ), array() )['cause_text'];
			$this->assertNotSame( '', $text, $cause );
		}
		$this->assertStringContainsString( 'Elementor', Api::format_item( array_merge( $row, array( 'cause' => 'builder' ) ), array() )['cause_text'] );
		$this->assertStringContainsString( '7', Api::format_item( array_merge( $row, array( 'cause' => 'unreadable' ) ), array() )['cause_text'] );
	}

	public function test_items_query_budget() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'attachment'" ); // phpcs:ignore WordPress.DB
		$post = self::factory()->post->create();
		$ids  = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$ids[] = self::factory()->attachment->create();
		}
		$this->run_scan();
		$scan = Jobs::data( 'scan' )['last']['id'];
		$refs = array();
		foreach ( $ids as $id ) {
			for ( $j = 0; $j < 3; $j++ ) {
				$refs[] = array(
					'media_id'  => $id,
					'type'      => 'content',
					'source_id' => $post,
					'label'     => 'p' . $j,
				);
			}
		}
		( new Store() )->add_evidence( $scan, $refs );
		wp_cache_flush();
		$before = $wpdb->num_queries;
		$res    = $this->call( 'GET', '/items', array( 'state' => 'all' ) );
		$this->assertSame( 50, count( $res->get_data()['items'] ) );
		$this->assertLessThanOrEqual( 15, $wpdb->num_queries - $before );
	}

	public function test_perfum_is_used_reads_the_last_scan() {
		$this->assertNull( perfum_is_used( 1 ) );
		$store = new Store();
		$store->insert_rows(
			7,
			array(
				array(
					'media_id' => 1,
					'size'     => 1,
				),
				array(
					'media_id' => 2,
					'size'     => 1,
				),
				array(
					'media_id' => 3,
					'size'     => 1,
				),
			)
		);
		$store->set_states(
			7,
			array(
				1 => array(
					'state' => 'used',
					'cause' => '',
				),
				2 => array(
					'state' => 'unused',
					'cause' => '',
				),
			)
		);
		$data         = Jobs::data( 'scan' );
		$data['last'] = array( 'id' => 7 );
		Jobs::set_data( 'scan', $data );
		$this->assertTrue( perfum_is_used( 1 ) );
		$this->assertFalse( perfum_is_used( 2 ) );
		$this->assertNull( perfum_is_used( 3 ) );
		$this->assertNull( perfum_is_used( 99 ) );
	}

	public function test_schedule_sets_weekly_then_off() {
		$res = $this->schedule( 'weekly' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'weekly', $res->get_data()['interval'] );
		$this->assertNotNull( $res->get_data()['next_run'] );
		$this->assertNotFalse( wp_next_scheduled( 'perfum_scheduled_scan' ) );
		$res = $this->schedule( 'off' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertNull( $res->get_data()['next_run'] );
		$this->assertFalse( wp_next_scheduled( 'perfum_scheduled_scan' ) );
	}

	public function test_schedule_rejects_unknown_interval() {
		$this->assertSame( 400, $this->schedule( 'hourly' )->get_status() );
		$this->assertFalse( wp_next_scheduled( 'perfum_scheduled_scan' ) );
	}

	public function test_schedule_refuses_editor_and_subscriber() {
		foreach ( array( 'editor', 'subscriber' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertSame( 403, $this->schedule( 'daily' )->get_status(), $role );
			$this->assertFalse( wp_next_scheduled( 'perfum_scheduled_scan' ), $role );
		}
	}

	private function schedule( string $interval ) {
		$request = new WP_REST_Request( 'POST', '/performant-unused-media/v1/schedule' );
		$request->set_body_params( array( 'interval' => $interval ) );
		return $this->server->dispatch( $request );
	}
}
