<?php
/**
 * Lifecycle: tables, verification, upgrade, deactivation (SPEC §14).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Lifecycle. Uses real tables: the suite's temporary-table filter is removed.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_all();
		delete_option( Lifecycle::VERSION_OPTION );
		delete_option( Lifecycle::ERROR_OPTION );
	}

	public function tear_down() {
		$this->drop_all();
		parent::tear_down();
	}

	private function drop_all(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $short ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table( $short ) ); // phpcs:ignore WordPress.DB
		}
	}

	private function columns( string $short ): array {
		global $wpdb;
		return $wpdb->get_col( 'SHOW COLUMNS FROM ' . Lifecycle::table( $short ) ); // phpcs:ignore WordPress.DB
	}

	private function keys( string $short ): array {
		global $wpdb;
		return array_values( array_unique( $wpdb->get_col( 'SHOW INDEX FROM ' . Lifecycle::table( $short ), 2 ) ) ); // phpcs:ignore WordPress.DB
	}

	public function test_activate_creates_tables_columns_and_keys() {
		Lifecycle::activate();
		$this->assertSame( array(), Lifecycle::verify() );
		$this->assertSame( array( 'scan_id', 'media_id', 'state', 'size', 'cause', 'evidence_count' ), $this->columns( 'results' ) );
		$this->assertSame( array( 'PRIMARY', 'state' ), $this->keys( 'results' ) );
		$this->assertSame( array( 'id', 'scan_id', 'media_id', 'source_type', 'source_id', 'label' ), $this->columns( 'evidence' ) );
		$this->assertSame( array( 'PRIMARY', 'media' ), $this->keys( 'evidence' ) );
		$this->assertSame( array( 'id', 'media_id', 'file_name', 'size', 'held_at', 'deleted_at', 'user_id' ), $this->columns( 'deleted' ) );
		$this->assertSame( array( 'PRIMARY', 'deleted_at' ), $this->keys( 'deleted' ) );
		$this->assertSame( '2', get_option( Lifecycle::VERSION_OPTION ) );
		// Read on every admin load by maybe_upgrade(): autoloaded, so it adds no query (SPEC §10).
		$this->assertArrayHasKey( Lifecycle::VERSION_OPTION, wp_load_alloptions( true ) );
	}

	public function test_orphans_table_is_created_verified_and_upgraded() {
		global $wpdb;
		Lifecycle::install();
		$this->assertSame( array( 'id', 'scan_id', 'path', 'size', 'modified', 'state', 'cause', 'places', 'places_count' ), $this->columns( 'orphans' ) );
		$this->assertSame( array( 'PRIMARY', 'state', 'path' ), $this->keys( 'orphans' ) );
		$wpdb->query( 'DROP TABLE ' . Lifecycle::table( 'orphans' ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( array( 'orphans' ), Lifecycle::verify() );
		update_option( Lifecycle::VERSION_OPTION, '1' );
		Lifecycle::maybe_upgrade();
		$this->assertSame( array(), Lifecycle::verify() );
		$this->assertSame( '2', get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_install_is_idempotent() {
		Lifecycle::install();
		Lifecycle::install();
		$this->assertSame( array(), Lifecycle::verify() );
		$this->assertSame( array( 'PRIMARY', 'media' ), $this->keys( 'evidence' ) );
	}

	public function test_maybe_upgrade_recreates_a_dropped_table() {
		global $wpdb;
		Lifecycle::install();
		$wpdb->query( 'DROP TABLE ' . Lifecycle::table( 'deleted' ) ); // phpcs:ignore WordPress.DB
		update_option( Lifecycle::ERROR_OPTION, array( 'deleted' ) );
		$this->assertSame( array( 'deleted' ), Lifecycle::verify() );
		delete_option( Lifecycle::VERSION_OPTION );
		Lifecycle::maybe_upgrade();
		$this->assertSame( array(), Lifecycle::verify() );
		$this->assertFalse( get_option( Lifecycle::ERROR_OPTION ) );
	}

	public function test_failed_create_is_recorded_not_thrown() {
		$filter = static function ( $query ) {
			return str_contains( $query, 'CREATE TABLE' ) && str_contains( $query, 'perfum_evidence' ) ? '' : $query;
		};
		add_filter( 'query', $filter );
		Lifecycle::install();
		remove_filter( 'query', $filter );
		$this->assertSame( array( 'evidence' ), get_option( Lifecycle::ERROR_OPTION ) );
	}

	public function test_deactivate_keeps_everything() {
		Lifecycle::activate();
		$id = self::factory()->attachment->create();
		add_post_meta( $id, '_perfum_held', '1' );
		Lifecycle::deactivate();
		$this->assertSame( array(), Lifecycle::verify() );
		$this->assertSame( '2', get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertSame( '1', get_post_meta( $id, '_perfum_held', true ) );
	}

	public function test_deactivate_removes_schedule_event_and_activate_restores_it() {
		$schedule = new \Performant\UnusedMedia\Scan\Schedule( new \Performant\UnusedMedia\Scan\Planner() );
		$schedule->set( 'weekly' );
		Lifecycle::deactivate();
		$this->assertFalse( wp_next_scheduled( 'perfum_scheduled_scan' ) );
		$this->assertSame( 'weekly', get_option( 'perfum_schedule' )['interval'] );
		Lifecycle::activate();
		$this->assertNotFalse( wp_next_scheduled( 'perfum_scheduled_scan' ) );
		$schedule->set( 'off' );
	}

	public function test_deactivate_keeps_orphans_table_and_unschedules_listing_and_activate_reschedules_it() {
		global $wpdb;
		Lifecycle::activate();
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Lifecycle::table( 'orphans' ),
			array(
				'scan_id'  => 1,
				'path'     => '2026/01/a.jpg',
				'modified' => '2026-01-01 00:00:00',
				'state'    => 'unused',
				'places'   => '',
			)
		);
		update_option( 'perfum_orphans', array( 'state' => 'running' ), false );
		wp_schedule_single_event( time(), 'perfum_job_step', array( 'orphans' ) );

		Lifecycle::deactivate();

		$this->assertSame( array(), Lifecycle::verify() );
		$this->assertSame( '1', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table( 'orphans' ) ) ); // phpcs:ignore WordPress.DB
		$this->assertFalse( wp_next_scheduled( 'perfum_job_step', array( 'orphans' ) ) );
		$this->assertSame( 'running', get_option( 'perfum_orphans' )['state'] );

		Lifecycle::activate();

		$this->assertNotFalse( wp_next_scheduled( 'perfum_job_step', array( 'orphans' ) ) );
		wp_clear_scheduled_hook( 'perfum_job_step', array( 'orphans' ) );
		delete_option( 'perfum_orphans' );
	}

	public function test_subsite_activation_is_per_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		global $wpdb;
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		Lifecycle::activate();
		$this->assertSame( $wpdb->base_prefix . $blog . '_perfum_results', Lifecycle::table( 'results' ) );
		$this->assertSame( array(), Lifecycle::verify() );
		restore_current_blog();
		$this->assertSame( array( 'results', 'evidence', 'deleted', 'orphans' ), Lifecycle::verify() );
		switch_to_blog( $blog );
		$this->drop_all();
		restore_current_blog();
	}

	public function test_stored_registry() {
		$this->assertSame(
			array(
				'options'      => array( 'perfum_scan', 'perfum_lock_scan', 'perfum_keep_data', 'perfum_db_version', 'perfum_install_error', 'perfum_schedule', 'perfum_orphans', 'perfum_lock_orphans' ),
				'site_options' => array( 'perfum_network_scan' ),
				'tables'       => array( 'perfum_results', 'perfum_evidence', 'perfum_deleted', 'perfum_orphans' ),
				'meta'         => array( '_perfum_held' ),
			),
			Lifecycle::stored()
		);
	}

	public function test_keep_data_is_off_by_default() {
		$this->assertFalse( Lifecycle::keep_data() );
	}

	public function test_keep_data_tick_and_untick_by_administrator() {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Lifecycle::KEEP_ACTION );
		Lifecycle::save_keep_data( array( 'keep_data' => '1' ) );
		$this->assertSame( '1', get_option( Lifecycle::KEEP_OPTION ) );
		$this->assertTrue( Lifecycle::keep_data() );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Lifecycle::KEEP_OPTION ) ); // phpcs:ignore WordPress.DB
		$this->assertContains( $autoload, array( 'no', 'off' ) );
		Lifecycle::save_keep_data( array() );
		$this->assertFalse( get_option( Lifecycle::KEEP_OPTION ) );
	}

	public function test_keep_data_wrong_nonce_changes_nothing() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = 'wrong';
		$this->expectException( \WPDieException::class );
		try {
			Lifecycle::save_keep_data( array( 'keep_data' => '1' ) );
		} finally {
			$this->assertFalse( Lifecycle::keep_data() );
		}
	}

	public function test_keep_data_editor_changes_nothing() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Lifecycle::KEEP_ACTION );
		$this->expectException( \WPDieException::class );
		try {
			Lifecycle::save_keep_data( array( 'keep_data' => '1' ) );
		} finally {
			$this->assertFalse( Lifecycle::keep_data() );
		}
	}

	public function test_keep_data_handler_is_hooked() {
		Lifecycle::register();
		$this->assertNotFalse( has_action( 'admin_post_perfum_keep_data' ) );
	}
}
