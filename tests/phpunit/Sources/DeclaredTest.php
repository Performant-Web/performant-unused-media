<?php
/**
 * Sources\Declared: media that code declares on the perfum_used_attachment_ids filter.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Sources\Declared;
use WP_UnitTestCase;

/**
 * Declared names the plugin behind each declaration.
 */
class DeclaredTest extends WP_UnitTestCase {

	/**
	 * Fixture plugin folder.
	 *
	 * @var string
	 */
	private string $dir = '';

	public function set_up() {
		parent::set_up();
		remove_all_filters( 'perfum_used_attachment_ids' );
		$this->dir = WP_PLUGIN_DIR . '/perfum-fixture';
	}

	public function tear_down() {
		remove_all_filters( 'perfum_used_attachment_ids' );
		if ( is_dir( $this->dir ) ) {
			array_map( 'unlink', glob( $this->dir . '/*' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			rmdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		wp_cache_delete( 'plugins', 'plugins' );
		parent::tear_down();
	}

	private function upload(): int {
		return self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
	}

	private function batch(): array {
		return ( new Declared( new Index(), new Store() ) )->batch( 0, microtime( true ) + 30, array() );
	}

	private function labels( array $refs ): array {
		return array_map( static fn( $r ) => array( $r['media_id'], $r['type'], $r['source_id'], $r['label'] ), $refs );
	}

	public function test_plugin_callback_is_named_by_its_header() {
		$id = $this->upload();
		mkdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions
			$this->dir . '/perfum-fixture.php',
			"<?php\n/**\n * Plugin Name: Fixture Gallery\n */\nfunction perfum_fixture_declare( \$ids ) {\n\t\$ids[] = " . $id . ";\n\treturn \$ids;\n}\n"
		);
		require_once $this->dir . '/perfum-fixture.php';
		wp_cache_delete( 'plugins', 'plugins' );
		add_filter( 'perfum_used_attachment_ids', 'perfum_fixture_declare' );

		$r = $this->batch();
		$this->assertSame( array( array( $id, 'declared', 0, 'Declared by Fixture Gallery' ) ), $this->labels( $r['refs'] ) );
		$this->assertTrue( $r['finished'] );
		$this->assertSame( 1, $r['done'] );
		$this->assertSame( array(), $r['unreadable'] );
	}

	public function test_closure_is_code_on_this_site_and_non_media_is_dropped() {
		$id   = $this->upload();
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		add_filter(
			'perfum_used_attachment_ids',
			static function ( $ids ) use ( $id, $page ) {
				return array_merge( $ids, array( $id, $page, -3, 'x' ) );
			}
		);
		$r = $this->batch();
		$this->assertSame( array( array( $id, 'declared', 0, 'Declared by Code on this site' ) ), $this->labels( $r['refs'] ) );
	}

	public function test_throwing_callback_is_unreadable_and_batch_finishes() {
		$id = $this->upload();
		add_filter(
			'perfum_used_attachment_ids',
			static function () {
				throw new \RuntimeException( 'boom' );
			},
			5
		);
		add_filter(
			'perfum_used_attachment_ids',
			static function ( $ids ) use ( $id ) {
				$ids[] = $id;
				return $ids;
			},
			20
		);
		$r = $this->batch();
		$this->assertTrue( $r['finished'] );
		$this->assertCount( 1, $r['unreadable'] );
		$this->assertStringContainsString( 'failed: boom', $r['unreadable'][0] );
		$this->assertCount( 1, $r['refs'] );
	}

	public function test_recheck_returns_only_the_asked_file() {
		$one = $this->upload();
		$two = $this->upload();
		add_filter(
			'perfum_used_attachment_ids',
			static function ( $ids ) use ( $one ) {
				$ids[] = $one;
				return $ids;
			}
		);
		$source = new Declared( new Index(), new Store() );
		$this->assertCount( 1, $source->recheck( array( $one ) )['refs'] );
		$this->assertSame( array(), $source->recheck( array( $two ) )['refs'] );
	}
}
