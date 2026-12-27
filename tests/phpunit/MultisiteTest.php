<?php
/**
 * Multisite: per-site isolation of scan, hold, restore and delete, and a new site after network activation (SPEC §11).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Admin\Screen;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Tests\Fixtures\DeleteCase;
use Performant\UnusedMedia\Tests\Fixtures\RefPhase;

require_once __DIR__ . '/Fixtures/DeleteCase.php';

/**
 * Two sites with files under the same names. Skipped outside multisite; the gate runs it in the multisite pass.
 */
class MultisiteTest extends DeleteCase {

	/**
	 * Sites this test created; their tables are dropped in tear_down (DDL is not rolled back).
	 *
	 * @var int[]
	 */
	private array $sites = array();

	public function tear_down() {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		foreach ( $this->sites as $site ) {
			switch_to_blog( $site );
			$this->drop_site_tables();
			restore_current_blog();
		}
		$left        = $this->tables_left();
		$this->sites = array();
		parent::tear_down();
		$this->assertSame( array(), $left, 'Tables left behind by the created sites.' );
	}

	/**
	 * Our tables that still exist for the sites this test created.
	 *
	 * @return string[]
	 */
	private function tables_left(): array {
		global $wpdb;
		$left = array();
		foreach ( $this->sites as $site ) {
			foreach ( Lifecycle::TABLES as $short ) {
				$name = $wpdb->get_blog_prefix( $site ) . 'perfum_' . $short;
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) ) { // phpcs:ignore WordPress.DB
					$left[] = $name;
				}
			}
		}
		return $left;
	}

	private function require_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
	}

	private function drop_site_tables(): void {
		global $wpdb;
		foreach ( Lifecycle::TABLES as $short ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table( $short ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * A new site, activated the way a subsite activation runs, with its own administrator. Leaves it current.
	 */
	private function new_site(): int {
		$site          = self::factory()->blog->create();
		$this->sites[] = $site;
		switch_to_blog( $site );
		Lifecycle::activate();
		$this->admin_here();
		return $site;
	}

	/**
	 * An administrator of the current site, logged in.
	 */
	private function admin_here(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_user_to_blog( get_current_blog_id(), $user, 'administrator' );
		wp_set_current_user( $user );
	}

	/**
	 * What a site stores and what the given attachments look like on its disk. Compared before and after another site works.
	 *
	 * @param int[] $ids Attachments of this site.
	 * @return array<string,mixed>
	 */
	private function site_state( array $ids ): array {
		global $wpdb;
		$state = array(
			'results' => $wpdb->get_results( 'SELECT scan_id, media_id, state, size FROM ' . Lifecycle::table( 'results' ) . ' ORDER BY scan_id, media_id', ARRAY_A ), // phpcs:ignore WordPress.DB
			'deleted' => $this->record_count(),
			'scan'    => get_option( 'perfum_scan' ),
		);
		foreach ( $ids as $id ) {
			$file                  = get_attached_file( $id );
			$state['files'][ $id ] = array(
				'exists' => is_file( $file ),
				'md5'    => is_file( $file ) ? md5_file( $file ) : null,
				'held'   => get_post_meta( $id, '_perfum_held', true ),
				'post'   => null !== get_post( $id ),
			);
		}
		return $state;
	}

	private function screen_html(): string {
		set_current_screen( 'media_page_performant-unused-media' );
		ob_start();
		try {
			( new Screen( new Planner( array() ) ) )->render();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	public function test_a_scan_on_one_site_writes_only_its_own_tables(): void {
		$this->require_multisite();
		list( $main_used, $main_free ) = $this->media( 2, 'Main' );
		RefPhase::$ids                 = array( $main_used );
		$this->scan();
		$before = $this->site_state( array( $main_used, $main_free ) );

		$this->new_site();
		list( $used, $free ) = $this->media( 2, 'Pic' );
		RefPhase::$ids       = array( $used );
		$this->scan();
		$this->assertSame( 'used', $this->row( $used )['state'] );
		$this->assertSame( 'unused', $this->row( $free )['state'] );

		restore_current_blog();
		$this->assertSame( $before, $this->site_state( array( $main_used, $main_free ) ) );
	}

	public function test_hold_restore_and_delete_on_one_site_leave_the_others_alone(): void {
		$this->require_multisite();
		$main = $this->held( 2 );
		$this->scan();
		$before = $this->site_state( $main );

		$this->new_site();
		$ids = $this->media( 3, 'Two' );
		$this->scan();
		$held = $this->call( '/hold', array( $ids[0], $ids[1] ) )->get_data();
		$this->assertCount( 2, $held['held'] );
		update_post_meta( $ids[0], '_perfum_held', time() - 31 * DAY_IN_SECONDS - 60 );
		$this->call( '/restore', array( $ids[1] ) );
		$this->assertFalse( metadata_exists( 'post', $ids[1], '_perfum_held' ) );

		$files = $this->files( $ids[0] );
		$check = $this->post_delete(
			array(
				'ids'   => array( $ids[0] ),
				'check' => true,
			)
		)->get_data();
		$this->assertSame( array( $ids[0] ), array_column( $check['deletable'], 'id' ) );
		$this->post_delete(
			array(
				'ids'     => array( $ids[0] ),
				'confirm' => 1,
			)
		);
		$this->assertFileDoesNotExist( $files[0] );
		$this->assertSame( 1, $this->record_count() );

		restore_current_blog();
		$this->assertSame( $before, $this->site_state( $main ) );
	}

	public function test_a_site_created_after_network_activation_gets_its_tables_on_first_admin_load(): void {
		$this->require_multisite();
		$site          = self::factory()->blog->create();
		$this->sites[] = $site;
		switch_to_blog( $site );
		$this->admin_here();

		$this->assertSame( array( 'results', 'evidence', 'deleted', 'orphans' ), Lifecycle::verify() );
		$this->assertStringContainsString( 'could not create its database tables', $this->screen_html() );
		$res = $this->call( '/scan', array() );
		$this->assertSame( 500, $res->get_status() );
		$this->assertSame( 'perfum_tables_missing', $res->get_data()['code'] );

		// Run our admin_init callback alone: core's admin_init callbacks reach WordPress.org, which the test sandbox cannot.
		$this->assertTrue( false !== has_action( 'admin_init', array( Lifecycle::class, 'maybe_upgrade' ) ) );
		Lifecycle::maybe_upgrade();
		$this->assertSame( array(), Lifecycle::verify() );
		$this->assertStringNotContainsString( 'could not create its database tables', $this->screen_html() );
	}
}
