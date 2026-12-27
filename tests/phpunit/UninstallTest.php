<?php
/**
 * Uninstall (uninstall.php): removes the tables, options and hold flags per site unless "Keep data" is ticked (SPEC §9, §14).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Admin\NetworkScreen;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Scan\Schedule;
use Performant\UnusedMedia\Tests\Fixtures\DeleteCase;

require_once __DIR__ . '/Fixtures/DeleteCase.php';

/**
 * Runs the real uninstall.php. DROP TABLE commits the test's transaction, so tear_down() removes by hand
 * what the test created and commits that too.
 */
class UninstallTest extends DeleteCase {

	/**
	 * Highest post and user IDs before the test, and the blogs it created.
	 *
	 * @var array{post:int, user:int, blogs:int[]}
	 */
	private array $before;

	public function set_up() {
		global $wpdb;
		parent::set_up();
		$this->before = array(
			'post'  => (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ), // phpcs:ignore WordPress.DB
			'user'  => (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->users}" ), // phpcs:ignore WordPress.DB
			'blogs' => array(),
		);
	}

	public function tear_down() {
		global $wpdb;
		foreach ( $this->before['blogs'] as $blog ) {
			// wpmu_delete_blog() drops only core tables; a subsite that kept its data still has ours.
			foreach ( Lifecycle::TABLES as $short ) {
				$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->get_blog_prefix( $blog ) . 'perfum_' . $short ); // phpcs:ignore WordPress.DB
			}
			wpmu_delete_blog( $blog, true );
		}
		Lifecycle::install();
		$post = $this->before['post'];
		foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE ID > {$post} AND post_type = 'attachment'" ) as $id ) { // phpcs:ignore WordPress.DB
			wp_delete_attachment( (int) $id, true );
		}
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id > {$post}" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID > {$post}" ); // phpcs:ignore WordPress.DB
		$user = $this->before['user'];
		$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE user_id > {$user}" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DELETE FROM {$wpdb->users} WHERE ID > {$user}" ); // phpcs:ignore WordPress.DB
		delete_option( 'perfum_keep_data' );
		delete_option( Schedule::OPTION );
		delete_option( 'perfum_orphans' );
		delete_option( 'perfum_lock_orphans' );
		wp_clear_scheduled_hook( Schedule::HOOK );
		delete_site_option( NetworkScreen::OPTION );
		wp_clear_scheduled_hook( NetworkScreen::HOOK );
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB
		parent::tear_down();
	}

	/**
	 * Run uninstall.php as WordPress does.
	 *
	 * @return array{options:string[], site_options:string[], tables:string[], meta:string[]} The lists the file holds.
	 */
	private function uninstall(): array {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			// WordPress reads this exact name.
			define( 'WP_UNINSTALL_PLUGIN', 'performant-unused-media/performant-unused-media.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		}
		include dirname( __DIR__, 2 ) . '/uninstall.php';
		wp_cache_flush();
		return $perfum_stored; // @phpstan-ignore variable.undefined (set by uninstall.php).
	}

	/**
	 * A scan, two holds, one deleted-record row, a file listing with one row, its lock, a scheduled step and
	 * a daily automatic scan.
	 *
	 * @return array<int,string> Attachment ID => md5 of its file.
	 */
	private function seed(): array {
		global $wpdb;
		$ids = $this->media( 3 );
		$this->scan();
		$this->assertSame( 200, $this->call( '/hold', array( $ids[0], $ids[1] ) )->get_status() );
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Lifecycle::table( 'deleted' ),
			array(
				'media_id'   => 999,
				'file_name'  => 'gone.jpg',
				'size'       => 10,
				'held_at'    => '2026-01-01 00:00:00',
				'deleted_at' => '2026-02-01 00:00:00',
			)
		);
		$this->seed_orphans();
		wp_schedule_single_event( time() + 60, 'perfum_job_step', array( 'scan' ) );
		( new Schedule( new Planner() ) )->set( 'daily' );
		$hashes = array();
		foreach ( $ids as $id ) {
			$hashes[ $id ] = md5_file( get_attached_file( $id ) );
		}
		return $hashes;
	}

	/**
	 * One listed file, the listing's state and its lock, on the current site.
	 */
	private function seed_orphans(): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Lifecycle::table( 'orphans' ),
			array(
				'scan_id'  => 1,
				'path'     => '2026/01/stray.jpg',
				'modified' => '2026-01-01 00:00:00',
				'state'    => 'unused',
				'places'   => '',
			)
		);
		update_option( 'perfum_orphans', array( 'state' => 'done' ), false );
		update_option( 'perfum_lock_orphans', time() + 60, false );
	}

	private function held_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_perfum_held'" ); // phpcs:ignore WordPress.DB
	}

	private function rows( string $short ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table( $short ) ); // phpcs:ignore WordPress.DB
	}

	private function assert_options_gone(): void {
		foreach ( Lifecycle::stored()['options'] as $option ) {
			$this->assertFalse( get_option( $option ), $option );
		}
		foreach ( Lifecycle::stored()['site_options'] as $option ) {
			$this->assertFalse( get_site_option( $option ), $option );
		}
	}

	private function assert_schedule_gone(): void {
		$this->assertFalse( get_option( Schedule::OPTION ) );
		$this->assertFalse( wp_next_scheduled( Schedule::HOOK ) );
	}

	private function assert_media_unchanged( array $hashes ): void {
		foreach ( $hashes as $id => $hash ) {
			$this->assertSame( 'attachment', get_post_type( $id ) );
			$this->assertFileExists( get_attached_file( $id ) );
			$this->assertSame( $hash, md5_file( get_attached_file( $id ) ) );
		}
	}

	public function test_removes_tables_options_flags_and_step_and_keeps_media(): void {
		$hashes = $this->seed();
		$this->assertSame( 2, $this->held_count() );
		$this->assertSame( 1, $this->rows( 'deleted' ) );
		$this->assertSame( 1, $this->rows( 'orphans' ) );
		$this->assertNotFalse( wp_next_scheduled( 'perfum_job_step', array( 'scan' ) ) );
		$this->assertNotFalse( wp_next_scheduled( Schedule::HOOK ) );

		$this->uninstall();

		$this->assertSame( Lifecycle::TABLES, Lifecycle::verify() );
		$this->assert_options_gone();
		$this->assertFalse( get_option( 'perfum_orphans' ) );
		$this->assertFalse( get_option( 'perfum_lock_orphans' ) );
		$this->assertSame( 0, $this->held_count() );
		$this->assertFalse( wp_next_scheduled( 'perfum_job_step', array( 'scan' ) ) );
		$this->assert_schedule_gone();
		$this->assert_media_unchanged( $hashes );
	}

	public function test_keep_data_keeps_tables_rows_and_flags_but_not_options(): void {
		$hashes = $this->seed();
		$counts = array(
			'results'  => $this->rows( 'results' ),
			'evidence' => $this->rows( 'evidence' ),
			'deleted'  => $this->rows( 'deleted' ),
			'orphans'  => $this->rows( 'orphans' ),
		);
		$this->assertSame( 3, $counts['results'] );
		update_option( 'perfum_keep_data', '1' );

		$this->uninstall();

		$this->assertSame( array(), Lifecycle::verify() );
		foreach ( $counts as $short => $count ) {
			$this->assertSame( $count, $this->rows( $short ), $short );
		}
		$this->assertSame( 2, $this->held_count() );
		$this->assert_options_gone();
		$this->assertFalse( get_option( 'perfum_orphans' ) );
		$this->assertFalse( get_option( 'perfum_lock_orphans' ) );
		$this->assertFalse( wp_next_scheduled( 'perfum_job_step', array( 'scan' ) ) );
		$this->assert_schedule_gone();
		$this->assert_media_unchanged( $hashes );
	}

	public function test_each_site_uses_its_own_keep_data(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$main                    = $this->media( 1 )[0];
		$blog                    = self::factory()->blog->create();
		$this->before['blogs'][] = $blog;
		update_post_meta( $main, '_perfum_held', time() );
		$this->seed_orphans();
		switch_to_blog( $blog );
		Lifecycle::install();
		$sub = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		update_post_meta( $sub, '_perfum_held', time() );
		$this->seed_orphans();
		update_option( 'perfum_keep_data', '1' );
		restore_current_blog();

		$this->uninstall();

		$this->assertSame( Lifecycle::TABLES, Lifecycle::verify() );
		$this->assertSame( 0, $this->held_count() );
		$this->assertFalse( get_option( 'perfum_orphans' ) );
		switch_to_blog( $blog );
		$this->assertSame( array(), Lifecycle::verify() );
		$this->assertSame( 1, $this->rows( 'orphans' ) );
		$this->assertSame( 1, $this->held_count() );
		$this->assertFalse( get_option( 'perfum_keep_data' ) );
		$this->assertFalse( get_option( 'perfum_orphans' ) );
		$this->assertFalse( get_option( 'perfum_lock_orphans' ) );
		restore_current_blog();
	}

	public function test_removes_network_scan_state_and_every_sites_schedule(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$blog                    = self::factory()->blog->create();
		$this->before['blogs'][] = $blog;
		( new Schedule( new Planner() ) )->set( 'weekly' );
		update_site_option( NetworkScreen::OPTION, array( 'status' => 'running' ) );
		NetworkScreen::schedule();
		$this->assertNotFalse( wp_next_scheduled( NetworkScreen::HOOK ) );
		switch_to_blog( $blog );
		Lifecycle::install();
		( new Schedule( new Planner() ) )->set( 'daily' );
		update_option( 'perfum_keep_data', '1' );
		restore_current_blog();

		$this->uninstall();

		$this->assertFalse( get_site_option( NetworkScreen::OPTION ) );
		$this->assertFalse( wp_next_scheduled( NetworkScreen::HOOK ) );
		$this->assert_schedule_gone();
		switch_to_blog( $blog );
		$this->assert_schedule_gone();
		restore_current_blog();
	}

	public function test_lists_equal_lifecycle_stored(): void {
		$this->assertSame( Lifecycle::stored(), $this->uninstall() );
	}
}
