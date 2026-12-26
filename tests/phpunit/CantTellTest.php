<?php
/**
 * Scan\Classifier: "Can't tell" and its cause (F3, Must never 2 and 7).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Classifier;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Tests\Fixtures\RefPhase;
use Performant\UnusedMedia\Tests\Fixtures\ScanCase;

require_once __DIR__ . '/Fixtures/ScanCase.php';

/**
 * Untested builders, unreadable sources and missing files.
 */
class CantTellTest extends ScanCase {

	public function tear_down() {
		remove_all_filters( 'perfum_untested_builders' );
		parent::tear_down();
	}

	public function test_untested_builder_makes_every_file_not_used_cant_tell() {
		add_filter( 'perfum_untested_builders', static fn() => array( 'Divi' ) );
		$used          = self::factory()->attachment->create();
		$other         = self::factory()->attachment->create();
		RefPhase::$ids = array( $used );
		$last          = $this->scan();
		$this->assertSame( array( 'Divi' ), $last['builders'] );
		$this->assertSame( 'used', $this->row( $used )['state'] );
		$this->assertSame( 'cant_tell', $this->row( $other )['state'] );
		$this->assertSame( 'builder', $this->row( $other )['cause'] );
	}

	public function test_no_builder_and_no_filter_gives_no_builders() {
		$this->assertFalse( defined( 'ET_BUILDER_VERSION' ) );
		self::factory()->attachment->create();
		$last = $this->scan();
		$this->assertSame( array(), $last['builders'] );
		$this->assertSame( array(), ( new Classifier( new Index(), new Store() ) )->untested_builders() );
	}

	public function test_unreadable_source_makes_files_not_used_cant_tell() {
		$used                 = self::factory()->attachment->create();
		$other                = self::factory()->attachment->create();
		RefPhase::$ids        = array( $used );
		RefPhase::$unreadable = 1;
		$last                 = $this->scan();
		$this->assertSame( 1, $last['unreadable_count'] );
		$this->assertSame( 'used', $this->row( $used )['state'] );
		$this->assertSame( 'cant_tell', $this->row( $other )['state'] );
		$this->assertSame( 'unreadable', $this->row( $other )['cause'] );
	}

	public function test_missing_file_is_cant_tell_with_or_without_a_builder() {
		$gone          = self::factory()->attachment->create();
		$here          = self::factory()->attachment->create();
		$this->missing = array( $gone );
		$this->scan();
		$this->assertSame( 'cant_tell', $this->row( $gone )['state'] );
		$this->assertSame( 'missing_file', $this->row( $gone )['cause'] );
		$this->assertSame( 'unused', $this->row( $here )['state'] );

		add_filter( 'perfum_untested_builders', static fn() => array( 'Divi' ) );
		$this->scan();
		$this->assertSame( 'missing_file', $this->row( $gone )['cause'] );
		$this->assertSame( 'builder', $this->row( $here )['cause'] );
	}

	public function test_elementor_is_reported_as_tested() {
		// The constant stays defined for the rest of the process; harmless, as a tested builder changes no scan result.
		if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
			define( 'ELEMENTOR_VERSION', '3.0.0' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Elementor's own constant.
		}
		$classifier = new Classifier( new Index(), new Store() );
		$this->assertTrue( $classifier->builders()['Elementor'] );
		$this->assertNotContains( 'Elementor', $classifier->untested_builders() );
	}
}
