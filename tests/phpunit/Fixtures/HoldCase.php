<?php
/**
 * Shared REST set-up for the hold and restore tests.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests\Fixtures;

use Performant\UnusedMedia\Api;
use WP_REST_Request;

require_once __DIR__ . '/ScanCase.php';

/**
 * Dispatches through WP_REST_Server with the fixture source.
 */
abstract class HoldCase extends ScanCase {

	/**
	 * Server.
	 *
	 * @var \WP_REST_Server
	 */
	protected $server;

	public function set_up() {
		parent::set_up();
		$this->server              = new \WP_REST_Server();
		$GLOBALS['wp_rest_server'] = $this->server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		remove_all_actions( 'rest_api_init' );
		( new Api( new \Performant\UnusedMedia\Scan\Planner() ) )->register();
		do_action( 'rest_api_init', $this->server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		parent::tear_down();
	}

	protected function call( string $route, array $ids, string $method = 'POST' ) {
		$request = new WP_REST_Request( $method, '/performant-unused-media/v1' . $route );
		if ( 'POST' === $method ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( array( 'ids' => $ids ) ) );
		} else {
			$request->set_query_params( $ids );
		}
		return $this->server->dispatch( $request );
	}

	protected function media( int $n, string $title = 'Pic' ): array {
		$ids = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$ids[] = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
			wp_update_post(
				array(
					'ID'         => end( $ids ),
					'post_title' => $title . ' ' . $i,
				)
			);
		}
		return $ids;
	}
}
