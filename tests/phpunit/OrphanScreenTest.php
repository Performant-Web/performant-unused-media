<?php
/**
 * Admin\OrphanTable and the "No media entry" view (SPEC F9).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Admin\Screen;
use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Scan\Planner;
use WP_UnitTestCase;

/**
 * Renders the page callback as an administrator.
 */
class OrphanScreenTest extends WP_UnitTestCase {

	private const PAGE = 'media_page_performant-unused-media';

	/**
	 * Screen under test.
	 *
	 * @var Screen
	 */
	private $screen;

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
		delete_option( 'perfum_scan' );
		$planner = new Planner( array() );
		$planner->register();
		$this->screen = new Screen( $planner );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( self::PAGE );
		$_GET['tab'] = 'orphans';
	}

	public function tear_down() {
		unset( $_GET['tab'], $_GET['state'] );
		delete_option( 'perfum_orphans' );
		$this->clear_scripts();
		parent::tear_down();
	}

	private function clear_scripts(): void {
		wp_dequeue_script( 'perfum-orphans' );
		wp_dequeue_script( 'perfum-screen' );
	}

	private function html(): string {
		ob_start();
		try {
			$this->screen->render();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	private function seed( int $count, array $job = array() ): void {
		global $wpdb;
		$table = Lifecycle::table( 'orphans' );
		for ( $i = 1; $i <= $count; $i++ ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB
				$table,
				array(
					'scan_id'      => 7,
					'path'         => sprintf( '2024/05/f%03d.png', $i ),
					'size'         => 1000 + ( $i % 10 ),
					'modified'     => '2024-05-01 10:00:00',
					'state'        => 'unreferenced',
					'cause'        => '',
					'places'       => '[]',
					'places_count' => 0,
				)
			);
		}
		update_option(
			'perfum_orphans',
			array_merge(
				array(
					'state' => 'done',
					'data'  => array(
						'scan_id' => 7,
						'phase'   => 'done',
					),
				),
				$job
			),
			false
		);
	}

	public function test_no_listing_yet() {
		$html = $this->html();
		$this->assertStringContainsString( 'No listing yet.', $html );
		$this->assertStringContainsString( 'Find files with no media entry', $html );
		$this->assertStringContainsString( 'No media entry', $html );
		$this->assertStringNotContainsString( 'class="count"', $html );
	}

	public function test_none_found() {
		$this->seed( 0 );
		$html = $this->html();
		$this->assertStringContainsString( 'No files without a media entry', $html );
		$this->assertStringContainsString( 'List again', $html );
	}

	public function test_unreadable_folders_and_failed() {
		$this->seed(
			2,
			array(
				'state' => 'failed',
				'error' => 'Disk went away',
				'data'  => array(
					'scan_id'          => 7,
					'unreadable'       => array( '2023/01' ),
					'unreadable_count' => 22,
				),
			)
		);
		$html = $this->html();
		$this->assertStringContainsString( 'Could not read these folders: 2023/01 and 2 more. The other folders are listed.', $html );
		$this->assertStringContainsString( 'The listing stopped: Disk went away', $html );
		$this->assertStringContainsString( 'Resume', $html );
	}

	public function test_list_is_read_only_and_ordered() {
		$this->seed( 60 );
		$page = $this->html();
		$html = substr( $page, (int) strpos( $page, 'id="perfum-orphans"' ), (int) strpos( $page, '<details' ) - (int) strpos( $page, 'id="perfum-orphans"' ) );
		$this->assertStringContainsString( 'No media entry <span class="count">(60)</span>', $page );
		$this->assertStringContainsString( '60 files without a media entry', $html );
		$this->assertStringNotContainsString( 'type="checkbox"', $html );
		$this->assertStringNotContainsString( 'bulkactions', $html );
		$this->assertStringNotContainsString( '<div class="row-actions', $html );
		$this->assertDoesNotMatchRegularExpression( '/hold|restore|delete/i', preg_replace( '/Nothing[^<]*/', '', $html ) );
		preg_match_all( '#>(2024/05/f\d+\.png)</a>#', $html, $m );
		$this->assertCount( 50, $m[1] );
		$this->assertSame( '2024/05/f009.png', $m[1][0] );
		$this->assertSame( '2024/05/f019.png', $m[1][1] );
	}

	public function test_page_stays_in_query_budget() {
		global $wpdb;
		$this->seed( 60 );
		$seen = array();
		$log  = static function ( $sql ) use ( &$seen ) {
			$seen[] = $sql;
			return $sql;
		};
		add_filter( 'query', $log );
		$this->html();
		remove_filter( 'query', $log );
		$this->assertLessThanOrEqual( 10, count( $seen ), implode( "\n", $seen ) );
	}

	public function test_script_only_on_orphans_tab() {
		$this->screen->menu();
		$hook = get_plugin_page_hookname( 'performant-unused-media', 'upload.php' );
		$this->screen->enqueue( $hook );
		$this->assertTrue( wp_script_is( 'perfum-orphans', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'perfum-screen', 'enqueued' ) );
		$this->clear_scripts();
		$_GET['tab'] = 'unused';
		$this->screen->enqueue( $hook );
		$this->assertFalse( wp_script_is( 'perfum-orphans', 'enqueued' ) );
	}
}
