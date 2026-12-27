<?php
/**
 * Admin\Screen: the states, the list and the script.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Admin\Screen;
use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Scan\Schedule;
use WP_UnitTestCase;

/**
 * Renders the page callback with output buffering, as an administrator.
 */
class ScreenTest extends WP_UnitTestCase {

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
		foreach ( Lifecycle::TABLES as $short ) {
			$wpdb->query( 'DELETE FROM ' . Lifecycle::table( $short ) ); // phpcs:ignore WordPress.DB
		}
		delete_option( 'perfum_scan' );
		delete_option( Lifecycle::ERROR_OPTION );
		$planner = new Planner( array() );
		$planner->register();
		$this->screen = new Screen( $planner );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( self::PAGE );
	}

	public function tear_down() {
		delete_option( 'perfum_scan' );
		delete_option( Lifecycle::ERROR_OPTION );
		unset( $_GET['tab'] );
		parent::tear_down();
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

	/**
	 * Write a finished scan with the given rows: [ state, size, cause, places ].
	 *
	 * @param array<int,array<int,mixed>> $files Files.
	 * @param array<string,mixed>         $extra Overrides for the last-scan summary.
	 * @return int[] Attachment IDs.
	 */
	private function finished_scan( array $files, array $extra = array() ): array {
		$store = new Store();
		$rows  = array();
		$ids   = array();
		foreach ( $files as $i => $f ) {
			$id     = self::factory()->attachment->create( array( 'post_title' => $f[3] ?? "File $i" ) );
			$ids[]  = $id;
			$rows[] = array(
				'media_id' => $id,
				'size'     => $f[1],
			);
		}
		$store->insert_rows( 1, $rows );
		$states = array();
		foreach ( $files as $i => $f ) {
			$states[ $ids[ $i ] ] = array(
				'state' => $f[0],
				'cause' => $f[2] ?? '',
			);
		}
		$store->set_states( 1, $states );
		$counts = $store->counts( 1 );
		update_option(
			'perfum_scan',
			array(
				'state' => 'done',
				'data'  => array(
					'last' => array_merge(
						array(
							'id'               => 1,
							'finished'         => time(),
							'counts'           => $counts,
							'sources'          => array( 'post content', 'post meta' ),
							'unreadable'       => array(),
							'unreadable_count' => 0,
							'builders'         => array(),
						),
						$extra
					),
				),
			),
			false
		);
		return $ids;
	}

	public function test_submenu_under_media_needs_manage_options() {
		$this->screen->menu();
		$this->assertNotEmpty( menu_page_url( Screen::SLUG, false ) );
		global $submenu;
		$found = array_filter(
			$submenu['upload.php'],
			static fn( $item ) => Screen::SLUG === $item[2]
		);
		$this->assertSame( 'manage_options', array_values( $found )[0][1] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( \WPDieException::class );
		$this->html();
	}

	public function test_diagnostics_footer_in_finished_state() {
		$this->finished_scan( array( array( 'unused', 10 ) ) );
		$html = $this->html();
		$this->assertStringContainsString( 'Copy diagnostics', $html );
		$this->assertStringContainsString( '<textarea id="perfum-diagnostics"', $html );
	}

	public function test_diagnostics_footer_when_tables_missing() {
		update_option( Lifecycle::ERROR_OPTION, 'results', false );
		$html = $this->html();
		$this->assertStringContainsString( 'Copy diagnostics', $html );
		$this->assertStringContainsString( '<textarea id="perfum-diagnostics"', $html );
	}

	public function test_keep_data_form_renders_with_option_state() {
		$this->finished_scan( array( array( 'unused', 10 ) ) );
		$html = $this->html();
		$this->assertStringContainsString( 'name="action" value="perfum_keep_data"', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( 'name="keep_data"', $html );
		$this->assertStringNotContainsString( 'checked', substr( $html, (int) strpos( $html, 'name="keep_data"' ), 40 ) );
		update_option( Lifecycle::KEEP_OPTION, '1', false );
		$html = $this->html();
		$this->assertMatchesRegularExpression( '/name="keep_data"[^>]*checked/', $html );
	}

	public function test_keep_data_form_absent_when_tables_missing() {
		update_option( Lifecycle::ERROR_OPTION, 'results', false );
		$this->assertStringNotContainsString( 'perfum_keep_data', $this->html() );
	}

	public function test_saved_notice_only_with_flag() {
		$this->assertStringNotContainsString( 'Saved.', $this->html() );
		$_GET['perfum_saved'] = '1';
		$html                 = $this->html();
		unset( $_GET['perfum_saved'] );
		$this->assertStringContainsString( 'Saved.', $html );
	}

	public function test_state_1_missing_tables() {
		update_option( Lifecycle::ERROR_OPTION, 'results' );
		$html = $this->html();
		$this->assertStringContainsString( 'could not create its database tables', $html );
		$this->assertStringNotContainsString( 'data-perfum-action="/scan"', $html );
	}

	public function test_state_2_running() {
		$p = new Planner( array() );
		$p->start();
		$html = $this->html();
		$this->assertStringContainsString( '<progress', $html );
		$this->assertStringContainsString( 'Step ', $html );
		$this->assertStringContainsString( 'data-perfum-action="/scan/cancel"', $html );
		$this->assertStringContainsString( 'data-polling="1"', $html );
		Jobs::unschedule( 'scan' );
	}

	public function test_state_3_failed() {
		update_option(
			'perfum_scan',
			array(
				'state' => 'failed',
				'error' => 'Out of memory',
			),
			false
		);
		$html = $this->html();
		$this->assertStringContainsString( 'Out of memory', $html );
		$this->assertStringContainsString( 'data-perfum-action="/scan/resume"', $html );
		$this->assertStringContainsString( 'Scan again', $html );
	}

	public function test_state_4_no_scan() {
		$html = $this->html();
		$this->assertStringContainsString( 'No scan yet', $html );
		$this->assertStringContainsString( 'data-perfum-action="/scan"', $html );
	}

	public function test_state_5_no_media() {
		$this->finished_scan( array() );
		$this->assertStringContainsString( 'No media files.', $this->html() );
	}

	public function test_state_6_finished_with_tabs_and_unused_size() {
		$this->finished_scan(
			array(
				array( 'used', 1000 ),
				array( 'unused', 2048 ),
				array( 'unused', 4096 ),
				array( 'cant_tell', 500, 'incomplete' ),
			)
		);
		$html = $this->html();
		$this->assertStringContainsString( 'Last scan:', $html );
		$this->assertStringContainsString( 'All <span class="count">(4)</span>', $html );
		$this->assertStringContainsString( 'Used <span class="count">(1)</span>', $html );
		$this->assertStringContainsString( 'Unused <span class="count">(2)</span>', $html );
		$this->assertStringContainsString( 'Can&#039;t tell <span class="count">(1)</span>', $html );
		$this->assertStringContainsString( 'Show the Can', $html );
		$_GET['tab'] = 'unused';
		$this->assertStringContainsString( 'Unused files use ' . size_format( 6144 ), $this->html() );
	}

	public function test_cancelled_scan_shows_previous_results() {
		$this->finished_scan( array( array( 'used', 10 ) ) );
		$data          = get_option( 'perfum_scan' );
		$data['state'] = 'cancelled';
		update_option( 'perfum_scan', $data, false );
		$this->assertStringContainsString( 'The last scan was cancelled', $this->html() );
	}

	public function test_places_are_capped_and_titles_escaped() {
		$ids   = $this->finished_scan( array( array( 'used', 10, '', '<script>alert(1)</script>' ) ) );
		$store = new Store();
		$refs  = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$refs[] = array(
				'media_id'  => $ids[0],
				'type'      => 'widget',
				'source_id' => 0,
				'label'     => "Place $i",
			);
		}
		$store->add_evidence( 1, $refs );
		$html = $this->html();
		$this->assertStringContainsString( 'Place 20', $html );
		$this->assertStringNotContainsString( 'Place 21', $html );
		$this->assertStringContainsString( 'and 5 more', $html );
		$this->assertStringNotContainsString( '<script>alert', $html );
	}

	public function test_script_only_on_our_page() {
		$this->screen->menu();
		wp_register_script( 'wp-api-fetch', '', array(), '1', true );
		wp_register_script( 'wp-a11y', '', array(), '1', true );
		$this->screen->enqueue( 'upload.php' );
		$this->assertFalse( wp_script_is( 'perfum-screen', 'enqueued' ) );
		$this->screen->enqueue( get_plugin_page_hookname( Screen::SLUG, 'upload.php' ) );
		$this->assertTrue( wp_script_is( 'perfum-screen', 'enqueued' ) );
	}

	public function test_copy_failed_message_is_localised_with_screen_script() {
		$this->screen->menu();
		wp_register_script( 'wp-api-fetch', '', array(), '1', true );
		wp_register_script( 'wp-a11y', '', array(), '1', true );
		$this->screen->enqueue( get_plugin_page_hookname( Screen::SLUG, 'upload.php' ) );
		$data = (string) wp_scripts()->get_data( 'perfum-screen', 'data' );
		$this->assertStringContainsString( '"copyFailed":"Could not copy. Select the text and copy it."', $data );
	}

	public function test_page_of_50_rows_stays_in_query_budget() {
		$files = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$files[] = array( 'used', 100 + $i );
		}
		$ids   = $this->finished_scan( $files );
		$posts = array();
		foreach ( $ids as $id ) {
			$post_id = self::factory()->post->create();
			for ( $n = 0; $n < 3; $n++ ) {
				$posts[] = array(
					'media_id'  => $id,
					'type'      => 'content',
					'source_id' => $post_id,
					'label'     => "Post $n",
				);
			}
		}
		( new Store() )->add_evidence( 1, $posts );
		wp_cache_flush();
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->html();
		$this->assertLessThanOrEqual( 15, $wpdb->num_queries - $before );
	}

	public function test_held_tab_and_checkboxes() {
		$ids = $this->finished_scan(
			array(
				array( 'unused', 100 ),
				array( 'unused', 200 ),
				array( 'used', 300 ),
				array( 'cant_tell', 400, 'incomplete' ),
			)
		);
		update_post_meta( $ids[1], '_perfum_held', 1700000000 );
		$_GET['tab'] = 'all';
		$html        = $this->html();
		$this->assertStringContainsString( 'Held <span class="count">(1)</span>', $html );
		$this->assertSame( 1, substr_count( $html, 'name="ids[]"' ) );
		$this->assertStringContainsString( 'value="' . $ids[0] . '"', $html );
		$this->assertStringNotContainsString( 'value="' . $ids[1] . '" data-size', $html );
		$this->assertStringContainsString( 'Held since', $html );
		foreach ( array( 'used', 'cant_tell' ) as $tab ) {
			$_GET['tab'] = $tab;
			$this->assertStringNotContainsString( 'name="ids[]"', $this->html() );
		}
	}

	public function test_held_tab_lists_oldest_hold_first_with_offer_date() {
		$ids = $this->finished_scan( array( array( 'unused', 100 ), array( 'unused', 200 ), array( 'unused', 300 ) ) );
		update_post_meta( $ids[0], '_perfum_held', 1700200000 );
		update_post_meta( $ids[1], '_perfum_held', 1700100000 );
		$_GET['tab'] = 'held';
		$html        = $this->html();
		$this->assertSame( 2, substr_count( $html, 'name="ids[]"' ) );
		$this->assertLessThan( strpos( $html, 'value="' . $ids[0] . '"' ), strpos( $html, 'value="' . $ids[1] . '"' ) );
		$this->assertStringContainsString( 'Delete offered from', $html );
		$this->assertStringContainsString( wp_date( get_option( 'date_format' ), 1700100000 + 30 * DAY_IN_SECONDS ), $html );
		$this->assertStringContainsString( 'data-perfum-restore="' . $ids[1] . '"', $html );
	}

	public function test_released_notice_on_held_tab() {
		$this->finished_scan(
			array( array( 'used', 100 ) ),
			array(
				'released' => array(
					'count'  => 22,
					'titles' => array( 'Alpha', 'Beta' ),
				),
			)
		);
		$_GET['tab'] = 'held';
		$html        = $this->html();
		$this->assertStringContainsString( '22 files left the hold', $html );
		$this->assertStringContainsString( 'Alpha, Beta', $html );
		$this->assertStringContainsString( 'and 20 more', $html );
		$_GET['tab'] = 'all';
		$this->assertStringNotContainsString( 'left the hold', $this->html() );
	}

	public function test_held_page_of_50_rows_stays_in_query_budget() {
		$files = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$files[] = array( 'unused', 100 + $i );
		}
		foreach ( $this->finished_scan( $files ) as $id ) {
			update_post_meta( $id, '_perfum_held', 1700000000 + $id );
		}
		$_GET['tab'] = 'held';
		wp_cache_flush();
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->html();
		$this->assertLessThanOrEqual( 15, $wpdb->num_queries - $before );
	}

	public function test_delete_bulk_action_only_on_held_tab() {
		$ids = $this->finished_scan( array( array( 'unused', 100 ), array( 'unused', 200 ) ) );
		update_post_meta( $ids[1], '_perfum_held', 1700000000 );
		foreach ( array( 'all', 'unused', 'used', 'cant_tell' ) as $tab ) {
			$_GET['tab'] = $tab;
			$this->assertStringNotContainsString( 'Delete permanently', $this->html(), $tab );
		}
		$_GET['tab'] = 'held';
		$html        = $this->html();
		$this->assertStringContainsString( '<option value="delete">Delete permanently…</option>', $html );
		$this->assertStringContainsString( '<option value="restore">Restore</option>', $html );
	}

	public function test_record_link_only_when_record_has_rows_and_carries_nonce() {
		$ids         = $this->finished_scan( array( array( 'unused', 100 ) ) );
		$_GET['tab'] = 'held';
		update_post_meta( $ids[0], '_perfum_held', 1700000000 );
		$this->assertStringNotContainsString( 'Download the record of deleted files', $this->html() );
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table( 'deleted' ),
			array(
				'media_id'   => 999,
				'file_name'  => 'gone.png',
				'size'       => 5,
				'held_at'    => gmdate( 'Y-m-d H:i:s' ),
				'deleted_at' => gmdate( 'Y-m-d H:i:s' ),
				'user_id'    => 1,
			)
		);
		$html = $this->html();
		$this->assertStringContainsString( 'Download the record of deleted files (last 90 days, CSV)', $html );
		$this->assertMatchesRegularExpression( '/deleted\.csv[^"]*_wpnonce=[a-f0-9]+/', $html );
		$_GET['tab'] = 'all';
		$this->assertStringNotContainsString( 'Download the record of deleted files', $this->html() );
	}

	public function test_schedule_select_shows_stored_interval_and_next_run() {
		( new Schedule( new Planner( array() ) ) )->set( 'weekly' );
		$html = $this->html();
		$this->assertStringContainsString( 'Scan automatically', $html );
		$this->assertMatchesRegularExpression( '/<option value="weekly"\s+selected=/', $html );
		$this->assertStringContainsString( 'id="perfum-schedule-save"', $html );
		$this->assertStringContainsString( 'Next automatic scan: ', $html );
		( new Schedule( new Planner( array() ) ) )->clear();
	}

	public function test_schedule_texts_for_each_result() {
		$expected = array(
			'running'        => 'did not start because a scan was already running.',
			'failed'         => 'did not start because the last scan failed. Choose Resume to finish it.',
			'tables_missing' => "did not start because the plugin's tables are missing.",
		);
		foreach ( $expected as $result => $text ) {
			$lines = Screen::schedule_lines(
				array(
					'interval'    => 'daily',
					'next_run'    => time() + 60,
					'last_run'    => time() - 60,
					'last_result' => $result,
					'overdue'     => false,
				)
			);
			$this->assertStringContainsString( 'Last automatic scan: ', implode( ' ', $lines ) );
			$this->assertStringContainsString( $text, implode( ' ', $lines ), $result );
		}
	}

	public function test_schedule_overdue_text_and_off_shows_none() {
		$lines = Screen::schedule_lines( array( 'interval' => 'daily', 'next_run' => null, 'last_run' => time() - 9, 'last_result' => 'started', 'overdue' => true ) ); // phpcs:ignore
		$this->assertStringContainsString( "WordPress's scheduler has not run on this site since", implode( ' ', $lines ) );
		$this->assertStringContainsString( 'the automatic scan is waiting. Scan still works.', implode( ' ', $lines ) );
		$off = Screen::schedule_lines( array( 'interval' => 'off', 'next_run' => null, 'last_run' => 0, 'last_result' => '', 'overdue' => false ) ); // phpcs:ignore
		$this->assertSame( array(), $off );
	}

	public function test_schedule_control_absent_when_tables_missing() {
		update_option( Lifecycle::ERROR_OPTION, 'results', false );
		$this->assertStringNotContainsString( 'perfum-schedule-save', $this->html() );
	}
}
