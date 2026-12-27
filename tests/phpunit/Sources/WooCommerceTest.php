<?php
/**
 * Sources\WooCommerce: product gallery, variation and category images.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Sources\WooCommerce;
use WP_UnitTestCase;

/**
 * Fixtures are plain posts and meta, so WooCommerce need not be loaded.
 */
class WooCommerceTest extends WP_UnitTestCase {

	private function upload(): int {
		return self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
	}

	private function product( array $args = array() ): int {
		$defaults = array(
			'post_title' => 'Mug',
			'post_type'  => 'product',
		);
		return self::factory()->post->create( array_merge( $defaults, $args ) );
	}

	private function set_title( int $post_id, string $title ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_title' => $title ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $post_id );
	}

	private function woo(): WooCommerce {
		return new WooCommerce( new Index(), new Store() );
	}

	private function run_batch( int $after = 0 ): array {
		return $this->woo()->batch( $after, microtime( true ) + 5, array() );
	}

	private function pairs( array $refs ): array {
		return array_map( static fn( $r ) => array( $r['media_id'], $r['type'], $r['source_id'], $r['label'] ), $refs );
	}

	public function test_gallery_variation_and_category_refs(): void {
		register_taxonomy( 'product_cat', 'product' );
		$a       = $this->upload();
		$b       = $this->upload();
		$c       = $this->upload();
		$product = $this->product();
		update_post_meta( $product, '_product_image_gallery', $a . ',999999' );
		$variation = $this->product(
			array(
				'post_type'   => 'product_variation',
				'post_parent' => $product,
				'post_title'  => 'Mug - Red',
			)
		);
		// With WooCommerce loaded (WOOCOMMERCE=on) the stored variation title comes back as the parent's ("Mug"), so set it directly (#64).
		$this->set_title( $variation, 'Mug - Red' );
		update_post_meta( $variation, '_thumbnail_id', $b );
		$term = self::factory()->term->create(
			array(
				'taxonomy' => 'product_cat',
				'name'     => 'Cups',
			)
		);
		update_term_meta( $term, 'thumbnail_id', $c );

		$this->assertEqualsCanonicalizing(
			array(
				array( $a, 'woo_gallery', $product, 'Gallery of product “Mug”' ),
				array( $b, 'woo_variation', $product, 'Image of variation “Mug - Red”' ),
				array( $c, 'woo_category', $term, 'Image of product category “Cups”' ),
			),
			$this->pairs( $this->run_batch()['refs'] )
		);
	}

	public function test_trashed_product_gallery_is_labelled(): void {
		$a       = $this->upload();
		$product = $this->product( array( 'post_status' => 'trash' ) );
		update_post_meta( $product, '_product_image_gallery', (string) $a );
		$this->assertSame( 'Gallery of product “Mug” (in trash)', $this->run_batch()['refs'][0]['label'] );
	}

	public function test_rows_are_read_in_batches_of_500_by_meta_id(): void {
		global $wpdb;
		$product = $this->product();
		for ( $i = 0; $i < 1200; $i++ ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB
				$wpdb->postmeta,
				array(
					'post_id'    => $product,
					'meta_key'   => '_product_image_gallery', // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery
				)
			);
		}
		$this->assertSame( 1200, $this->woo()->total() );
		$one = $this->run_batch();
		$two = $this->run_batch( $one['next'] );
		$tri = $this->run_batch( $two['next'] );
		$this->assertSame( array( 500, 500, 200 ), array( $one['done'], $two['done'], $tri['done'] ) );
		$this->assertSame( array( false, false, true ), array( $one['finished'], $two['finished'], $tri['finished'] ) );
		$this->assertGreaterThan( $one['next'], $two['next'] );
	}

	public function test_recheck_finds_a_variation_only_image(): void {
		$used   = $this->upload();
		$unused = $this->upload();
		$parent = $this->product();
		$var    = $this->product(
			array(
				'post_type'   => 'product_variation',
				'post_parent' => $parent,
			)
		);
		update_post_meta( $var, '_thumbnail_id', $used );
		update_post_meta( $parent, '_product_image_gallery', '9' . $used . ',' . $used );

		$found = $this->woo()->recheck( array( $used, $unused ) );
		$this->assertEqualsCanonicalizing( array( 'woo_variation', 'woo_gallery' ), wp_list_pluck( $found['refs'], 'type' ) );
		$this->assertSame( array( $used, $used ), wp_list_pluck( $found['refs'], 'media_id' ) );
		$this->assertSame( array(), $this->woo()->recheck( array( $unused ) )['refs'] );
	}

	public function test_recheck_matches_the_scan_for_a_gallery_with_spaces(): void {
		$a       = $this->upload();
		$b       = $this->upload();
		$product = $this->product();
		update_post_meta( $product, '_product_image_gallery', $a . ', ' . $b );

		$scanned = $this->pairs( $this->run_batch()['refs'] );
		$found   = $this->pairs( $this->woo()->recheck( array( $a, $b ) )['refs'] );
		$this->assertCount( 2, $found );
		$this->assertEqualsCanonicalizing( $scanned, $found );
	}

	public function test_without_woocommerce_the_scan_never_reaches_the_phase(): void {
		// A class cannot be unloaded in PHP, so this path can only run when WooCommerce is absent (WOOCOMMERCE=off).
		if ( class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is loaded (WOOCOMMERCE=on); this test covers the scan without it. See #43.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( Lifecycle::verify() ) {
			Lifecycle::install();
		}
		delete_option( 'perfum_scan' );
		delete_option( 'perfum_lock_scan' );
		$planner = new Planner();
		$planner->register( 30 );
		$planner->start();
		$seen = array();
		for ( $i = 0; $i < 200; $i++ ) {
			if ( 'running' !== Jobs::status( 'scan' )['state'] ) {
				break;
			}
			$seen[] = $planner->status()['phase'];
			Jobs::run_step( 'scan' );
		}
		Jobs::unschedule( 'scan' );
		$this->assertNotContains( 'woocommerce', $seen );
		$this->assertContains( 'meta', $seen );
	}
}
