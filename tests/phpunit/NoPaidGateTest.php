<?php
/**
 * SPEC §12 P4: every flow works with no key or account.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Tests\Fixtures\DeleteCase;
use WP_REST_Request;

require_once __DIR__ . '/Fixtures/DeleteCase.php';

/**
 * Scan, list, hold, restore, delete and export as an administrator with defaults only.
 */
class NoPaidGateTest extends DeleteCase {

	private function get( string $route ) {
		return $this->server->dispatch( new WP_REST_Request( 'GET', '/performant-unused-media/v1' . $route ) );
	}

	private function ok( $res, string $what ): void {
		$this->assertSame( 200, $res->get_status(), $what . ': ' . wp_json_encode( $res->get_data() ) );
	}

	public function test_every_flow_succeeds_with_defaults(): void {
		$ids = $this->media( 3 );
		$this->planner();

		$res = $this->server->dispatch( new WP_REST_Request( 'POST', '/performant-unused-media/v1/scan' ) );
		$this->assertContains( $res->get_status(), array( 200, 202 ), 'scan' );
		$steps = 0;
		while ( $steps++ < 100 && 'running' === Jobs::status( 'scan' )['state'] ) {
			Jobs::run_step( 'scan' );
		}
		$this->assertSame( 'done', Jobs::status( 'scan' )['state'] );

		$items = $this->get( '/items' );
		$this->ok( $items, 'items' );
		$this->assertCount( 3, $items->get_data()['items'] );

		$this->ok( $this->call( '/hold', $ids ), 'hold' );
		$this->ok( $this->call( '/restore', $ids ), 'restore' );
		$this->ok( $this->call( '/hold', $ids ), 'hold again' );
		foreach ( $ids as $id ) {
			update_post_meta( $id, '_perfum_held', time() - 31 * DAY_IN_SECONDS - 60 );
		}
		$this->ok(
			$this->post_delete(
				array(
					'ids'   => $ids,
					'check' => true,
				)
			),
			'delete check'
		);
		$res = $this->post_delete(
			array(
				'ids'     => $ids,
				'confirm' => 3,
			)
		);
		$this->ok( $res, 'delete' );
		$this->assertCount( 3, $res->get_data()['deleted'] );
		$this->ok( $this->get( '/deleted.csv' ), 'deleted.csv' );
	}

	public function test_source_has_no_remote_call_licence_or_key_setting(): void {
		$root = dirname( __DIR__, 2 );
		$php  = array( $root . '/performant-unused-media.php' );
		$iter = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iter as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$php[] = $file->getPathname();
			}
		}
		$this->assertNotEmpty( $php );
		foreach ( $php as $path ) {
			$code = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$this->assertDoesNotMatchRegularExpression( '/wp_remote_|wp_safe_remote_/', $code, $path );
			$this->assertDoesNotMatchRegularExpression( '/(?:(?:get|update|add|delete)_(?:site_)?option|define|defined|apply_filters)\s*\(\s*[\'"][^\'"]*(?:licen|key)/i', $code, $path );
		}
	}
}
