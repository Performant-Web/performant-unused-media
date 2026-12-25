<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFUM_VERSION' ) );
		$this->assertTrue( defined( 'PERFUM_FILE' ) );
		$this->assertTrue( defined( 'PERFUM_DIR' ) );
		$this->assertFileExists( PERFUM_FILE );
	}

	public function test_version_constant_matches_the_header_and_the_readme() {
		$data = get_plugin_data( PERFUM_FILE, false, false );
		$this->assertSame( $data['Version'], PERFUM_VERSION );
		$this->assertStringContainsString( 'Stable tag: ' . PERFUM_VERSION . "\n", (string) file_get_contents( PERFUM_DIR . '/readme.txt' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perfum_loaded' ) );
	}
}
