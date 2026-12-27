<?php
/**
 * The Network Admin page (SPEC §9 component 17, F11).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Admin\NetworkScreen;
use Performant\UnusedMedia\Scan\Planner;
use WP_UnitTestCase;

/**
 * Menu, capability, rows, states and query budget of the network page.
 */
class NetworkScreenTest extends WP_UnitTestCase {

	/**
	 * Queries the page makes besides its per-site ones: the site count, the site list, the user and
	 * capability reads, and the options the table header reads.
	 */
	private const FIXED_OVERHEAD = 25;

	public function set_up() {
		parent::set_up();
		delete_site_option( NetworkScreen::OPTION );
	}

	public function tear_down() {
		delete_site_option( NetworkScreen::OPTION );
		delete_site_option( 'active_sitewide_plugins' );
		parent::tear_down();
	}

	private function multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( PERFUM_FILE ) => time() ) );
	}

	private function super_admin(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $user );
		wp_set_current_user( $user );
	}

	private function live(): array {
		return array(
			'count'    => true,
			'deleted'  => 0,
			'archived' => 0,
			'spam'     => 0,
		);
	}

	private function result( string $state, string $error = '' ): array {
		return array(
			'state'    => $state,
			'error'    => $error,
			'finished' => time(),
		);
	}

	/**
	 * Render the page; the last page by default, where the newest sites are.
	 *
	 * @param int $paged Page, or 0 for the last.
	 */
	private function page( int $paged = 0 ): string {
		if ( 0 === $paged ) {
			$paged = max( 1, (int) ceil( (int) get_sites( $this->live() ) / NetworkScreen::PER_PAGE ) );
		}
		$_GET['paged'] = (string) $paged;
		$level         = ob_get_level();
		ob_start();
		try {
			( new NetworkScreen( new Planner() ) )->render();
			return (string) ob_get_contents();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	public function test_the_submenu_is_under_settings_for_a_super_admin(): void {
		$this->multisite();
		$this->super_admin();
		( new NetworkScreen( new Planner() ) )->menu();
		$slugs = wp_list_pluck( $GLOBALS['submenu']['settings.php'] ?? array(), 2 );
		$this->assertContains( NetworkScreen::SLUG, $slugs );
	}

	public function test_a_subsite_administrator_is_refused(): void {
		$this->multisite();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->expectException( 'WPDieException' );
		$this->page();
	}

	public function test_rows_link_to_each_sites_screen_and_no_control_changes_a_file(): void {
		$this->multisite();
		$this->super_admin();
		$site = self::factory()->blog->create();
		$html = $this->page();
		$this->assertStringContainsString( esc_url( get_admin_url( $site, 'upload.php?page=performant-unused-media' ) ), $html );
		$this->assertStringContainsString( 'Never', $html );
		$this->assertStringContainsString( 'Scan all sites', $html );
		$this->assertSame( 1, substr_count( $html, 'data-perfum-action' ) );
		$this->assertStringNotContainsString( '/hold', $html );
		$this->assertStringNotContainsString( '/restore', $html );
		$this->assertStringNotContainsString( '/delete', $html );
		$this->assertStringNotContainsString( '<input type="checkbox"', $html );
	}

	public function test_empty_running_done_and_failed_texts(): void {
		$this->multisite();
		$this->super_admin();
		$a = self::factory()->blog->create();
		$b = self::factory()->blog->create();
		$this->assertStringContainsString( 'No network scan yet. Each site&#039;s own last scan is shown below.', $this->page() );

		update_site_option(
			NetworkScreen::OPTION,
			array(
				'state'   => 'running',
				'queue'   => array( $b ),
				'current' => $a,
				'sites'   => array( 1 => $this->result( 'done' ) ),
			)
		);
		$html = $this->page();
		$this->assertStringContainsString( 'Scanning site 2 of 3', $html );
		$this->assertStringContainsString( 'Queued', $html );
		$this->assertStringContainsString( 'Scanning: step', $html );
		$this->assertStringContainsString( ' disabled', $html );

		update_site_option(
			NetworkScreen::OPTION,
			array(
				'state'    => 'done',
				'finished' => time(),
				'sites'    => array(
					$a => $this->result( 'failed', 'Tables missing' ),
					$b => $this->result( 'done' ),
				),
			)
		);
		$html = $this->page();
		$this->assertStringContainsString( 'Network scan finished on', $html );
		$this->assertStringContainsString( 'Failed: Tables missing', $html );
	}

	public function test_twenty_sites_stay_inside_the_query_budget(): void {
		$this->multisite();
		$this->super_admin();
		for ( $i = 0; $i < 19; $i++ ) {
			self::factory()->blog->create();
		}
		$this->page( 1 ); // Warm the caches the page itself would fill once.
		$before = get_num_queries();
		$this->page( 1 );
		$used = get_num_queries() - $before;
		$this->assertLessThanOrEqual( 3 * 20 + self::FIXED_OVERHEAD, $used );
	}

	public function test_a_single_site_adds_no_network_menu(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only.' );
		}
		$this->assertFalse( NetworkScreen::enabled() );
		$this->assertFalse( has_action( 'network_admin_menu' ) );
	}
}
