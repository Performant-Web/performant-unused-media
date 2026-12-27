<?php
/**
 * Lifecycle diagnostics: the F8 block and its Site Health section.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Results\Store;
use WP_UnitTestCase;

/**
 * Checks fields, order, counts and that no file name leaks.
 */
class DiagnosticsTest extends WP_UnitTestCase {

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
	}

	public function tear_down() {
		delete_option( 'perfum_scan' );
		remove_all_filters( 'perfum_untested_builders' );
		parent::tear_down();
	}

	private function scan(): void {
		$id    = self::factory()->attachment->create(
			array(
				'post_title' => 'secret-name.jpg',
				'file'       => 'secret-name.jpg',
			)
		);
		$store = new Store();
		$store->insert_rows(
			1,
			array(
				array(
					'media_id' => $id,
					'size'     => 10,
				),
			)
		);
		$store->set_states( 1, array( $id => array( 'state' => Store::UNUSED, 'cause' => '' ) ) ); // phpcs:ignore
		update_option(
			'perfum_scan',
			array(
				'state' => 'done',
				'data'  => array(
					'last' => array(
						'id'       => 1,
						'finished' => time(),
						'counts'   => $store->counts( 1 ),
					),
				),
			),
			false
		);
	}

	public function test_no_scan_yet_and_woocommerce_absent() {
		$d = Lifecycle::diagnostics();
		$this->assertSame( 'No scan yet', $d['Last scan'] );
		$this->assertSame( 'Not active', $d['WooCommerce'] );
		$this->assertSame( 'OK', $d['Tables'] );
	}

	public function test_fields_in_order_counts_and_no_file_names() {
		$this->scan();
		$this->assertSame(
			array( 'Plugin version', 'WordPress version', 'PHP version', 'Multisite', 'WooCommerce', 'Page builders', 'Tables', 'Scan state', 'Last scan', 'Counts', 'Hold days', 'Scan automatically' ),
			array_keys( Lifecycle::diagnostics() )
		);
		$text = Lifecycle::diagnostics_text();
		$this->assertStringContainsString( 'Counts: Used 0, Unused 1, Can\'t tell 0, Held 0', $text );
		$this->assertStringContainsString( 'Hold days: 30', $text );
		$this->assertStringNotContainsString( 'secret-name', $text );
		$this->assertStringNotContainsString( wp_get_upload_dir()['basedir'], $text );
		$this->assertStringNotContainsString( 'uploads', $text );
	}

	public function test_schedule_line_off_and_weekly() {
		delete_option( 'perfum_schedule' );
		$this->assertSame( 'Off; last run: never; next run: none', Lifecycle::diagnostics()['Scan automatically'] );
		$schedule = new \Performant\UnusedMedia\Scan\Schedule( new \Performant\UnusedMedia\Scan\Planner( array() ) );
		$schedule->set( 'weekly' );
		update_option( 'perfum_schedule', array_merge( get_option( 'perfum_schedule' ), array( 'last_run' => time() - 60 ) ), false );
		$line = Lifecycle::diagnostics()['Scan automatically'];
		$this->assertMatchesRegularExpression( '/^Weekly; last run: (?!never).+; next run: (?!none).+$/', $line );
		$schedule->clear();
		delete_option( 'perfum_schedule' );
	}

	public function test_builders_tested_and_untested() {
		add_filter( 'perfum_untested_builders', static fn( $n ) => array_merge( $n, array( 'Acme Builder' ) ) );
		// The constant stays defined for the rest of the process; harmless, as a tested builder changes no scan result.
		if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
			define( 'ELEMENTOR_VERSION', '3.0' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		}
		$builders = Lifecycle::diagnostics()['Page builders'];
		$this->assertStringContainsString( 'Elementor (tested)', $builders );
		$this->assertStringContainsString( 'Acme Builder (not tested)', $builders );
	}

	public function test_site_health_section_matches() {
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$this->assertArrayHasKey( 'performant-unused-media', $info );
		$values = array_column( $info['performant-unused-media']['fields'], 'value', 'label' );
		$this->assertSame( Lifecycle::diagnostics(), $values );
	}
}
