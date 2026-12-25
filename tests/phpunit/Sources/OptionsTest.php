<?php
/**
 * Sources\Options: media used in options, widgets, theme mods, the site icon and the logo.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Sources\Options;
use WP_UnitTestCase;

/**
 * Drives batch() from cursor 0 until it is finished.
 */
class OptionsTest extends WP_UnitTestCase {

	private function upload( string $file = '' ): int {
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		if ( '' !== $file ) {
			update_post_meta( $id, '_wp_attached_file', $file );
		}
		return $id;
	}

	private function options(): Options {
		return new Options( new Index(), new Store() );
	}

	/**
	 * Run every batch.
	 *
	 * @return array{refs: array, unreadable: array, sizes: int[], cursors: int[]}
	 */
	private function run_all(): array {
		$options = $this->options();
		$out     = array(
			'refs'       => array(),
			'unreadable' => array(),
			'sizes'      => array(),
			'cursors'    => array(),
		);
		$after   = 0;
		do {
			$r                 = $options->batch( $after, microtime( true ) + 30, array() );
			$out['refs']       = array_merge( $out['refs'], $r['refs'] );
			$out['unreadable'] = array_merge( $out['unreadable'], $r['unreadable'] );
			$out['sizes'][]    = $r['done'];
			$out['cursors'][]  = $r['next'];
			$after             = $r['next'];
		} while ( ! $r['finished'] );
		return $out;
	}

	private function pairs( array $refs ): array {
		return array_map( static fn( $r ) => array( $r['media_id'], $r['type'], $r['label'], $r['source_id'] ), $refs );
	}

	private function raw_option( string $name, string $value ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_site_icon_logo_and_theme_mods(): void {
		$icon = $this->upload();
		$logo = $this->upload();
		$hdr  = $this->upload();
		$bg   = $this->upload( '2026/12/bg.jpg' );
		update_option( 'site_icon', $icon );
		$theme = get_stylesheet();
		set_theme_mod( 'custom_logo', $logo );
		set_theme_mod( 'header_image_data', array( 'attachment_id' => $hdr ) );
		set_theme_mod( 'background_image', wp_get_upload_dir()['baseurl'] . '/2026/12/bg-1024x768.jpg' );

		$pairs = $this->pairs( $this->run_all()['refs'] );
		$this->assertContains( array( $icon, 'site_icon', 'Site icon', 0 ), $pairs );
		$this->assertContains( array( $logo, 'custom_logo', "Site logo (theme $theme)", 0 ), $pairs );
		$this->assertContains( array( $hdr, 'theme_mod', "Customizer setting header_image_data (theme $theme)", 0 ), $pairs );
		$this->assertContains( array( $bg, 'theme_mod', "Customizer setting background_image (theme $theme)", 0 ), $pairs );
	}

	public function test_widgets(): void {
		$a   = $this->upload();
		$b   = $this->upload();
		$c   = $this->upload( '2026/12/c.jpg' );
		$url = wp_get_upload_dir()['baseurl'] . '/2026/12/c.jpg';
		update_option(
			'widget_media_image',
			array(
				2              => array(
					'attachment_id' => $a,
					'title'         => 'Banner',
				),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'widget_text',
			array(
				3              => array(
					'title' => 'Old',
					'text'  => '<img class="wp-image-' . $b . '">',
				),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'widget_block',
			array(
				4              => array( 'content' => '<!-- wp:image --><img src="' . $url . '"/><!-- /wp:image -->' ),
				'_multiwidget' => 1,
			)
		);
		update_option(
			'sidebars_widgets',
			array(
				'sidebar-1'           => array( 'media_image-2', 'block-4' ),
				'wp_inactive_widgets' => array( 'text-3' ),
			)
		);
		$pairs = $this->pairs( $this->run_all()['refs'] );
		$this->assertContains( array( $a, 'widget', 'Widget “Banner”', 0 ), $pairs );
		$this->assertContains( array( $b, 'widget', 'Widget “Old” (inactive)', 0 ), $pairs );
		$this->assertContains( array( $c, 'widget', 'Widget “block”', 0 ), $pairs );
	}

	public function test_plain_options_transients_and_core_numbers(): void {
		$id = $this->upload();
		update_option( 'mytheme_banner', $id );
		update_option( 'thumbnail_size_w', $id );
		set_transient( 'perfum_t_test', wp_get_attachment_url( $id ) );
		set_transient( 'someone_cache', wp_get_attachment_url( $id ) );
		$refs = $this->run_all()['refs'];
		$this->assertSame( array( array( $id, 'option', 'Setting mytheme_banner', 0 ) ), $this->pairs( $refs ) );
	}

	public function test_unreadable_values(): void {
		$this->raw_option( 'bad_serialized', 'a:2:{s:1:"a";' );
		$this->raw_option( 'huge_value', str_repeat( 'a', 2097153 ) );
		$unreadable = $this->run_all()['unreadable'];
		$this->assertContains( 'Setting bad_serialized could not be read', $unreadable );
		$this->assertContains( 'Setting huge_value is over 2 MB', $unreadable );
	}

	public function test_batches_of_at_most_200_in_ascending_order(): void {
		for ( $i = 0; $i < 450; $i++ ) {
			$this->raw_option( "bulk_$i", 'x' );
		}
		$run = $this->run_all();
		$this->assertGreaterThanOrEqual( 3, count( $run['sizes'] ) );
		$this->assertLessThanOrEqual( 200, max( $run['sizes'] ) );
		$sorted = $run['cursors'];
		sort( $sorted );
		$this->assertSame( $sorted, $run['cursors'] );
		$this->assertSame( $this->options()->total(), array_sum( $run['sizes'] ) );
	}

	public function test_past_deadline_stops_after_one_row(): void {
		$r = $this->options()->batch( 0, microtime( true ) - 1, array() );
		$this->assertSame( 1, $r['done'] );
		$this->assertFalse( $r['finished'] );
	}

	public function test_recheck_finds_logo_and_not_unused_file(): void {
		$logo   = $this->upload();
		$unused = $this->upload( '2026/12/unused.jpg' );
		set_theme_mod( 'custom_logo', $logo );
		$result = $this->options()->recheck( array( $logo, $unused ) );
		$theme  = get_stylesheet();
		$pairs  = $this->pairs( $result['refs'] );
		$this->assertContains( array( $logo, 'custom_logo', "Site logo (theme $theme)", 0 ), $pairs );
		$this->assertSame( array( $logo ), array_values( array_unique( wp_list_pluck( $result['refs'], 'media_id' ) ) ) );
		$this->assertSame( array(), $result['unreadable'] );
	}
}
