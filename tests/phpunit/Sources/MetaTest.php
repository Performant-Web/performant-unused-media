<?php
/**
 * Sources\Meta: media used in post meta.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Sources\Meta;
use WP_UnitTestCase;

/**
 * Calls batch() directly on fixture posts.
 */
class MetaTest extends WP_UnitTestCase {

	private function upload( string $file = '' ): int {
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		if ( '' !== $file ) {
			update_post_meta( $id, '_wp_attached_file', $file );
		}
		return $id;
	}

	private function post( array $args = array() ): int {
		return self::factory()->post->create( array_merge( array( 'post_title' => 'My post' ), $args ) );
	}

	/**
	 * Insert meta as is, without WordPress slashing or serializing it.
	 *
	 * @param int    $post  Post ID.
	 * @param string $key   Meta key.
	 * @param string $value Meta value.
	 */
	private function raw_meta( int $post, string $key, string $value ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (%d, %s, %s)", $post, $key, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function run_batch( int $after = 0 ): array {
		$meta = new Meta( new Index(), new Store() );
		return $meta->batch( $after, microtime( true ) + 5, array() );
	}

	private function pairs( array $result ): array {
		return array_map( static fn( $r ) => array( $r['media_id'], $r['source_id'], $r['label'], $r['type'] ), $result['refs'] );
	}

	public function test_thumbnail_gives_featured_ref(): void {
		$id   = $this->upload();
		$post = $this->post();
		update_post_meta( $post, '_thumbnail_id', $id );
		$this->assertSame( array( array( $id, $post, 'Featured image of “My post”', 'featured' ) ), $this->pairs( $this->run_batch() ) );
	}

	public function test_elementor_json_gives_id_and_url_refs(): void {
		$a    = $this->upload();
		$b    = $this->upload( '2026/12/b.jpg' );
		$url  = wp_get_upload_dir()['baseurl'] . '/2026/12/b-300x200.jpg';
		$json = '[{"elType":"widget","settings":{"image":{"id":"' . $a . '","url":"' . str_replace( '/', '\\/', $url ) . '"}}}]';
		$post = $this->post();
		$this->raw_meta( $post, '_elementor_data', $json );
		$result = $this->run_batch();
		$this->assertEqualsCanonicalizing( array( $a, $b ), wp_list_pluck( $result['refs'], 'media_id' ) );
		$this->assertSame( 'Custom field _elementor_data of “My post”', $result['refs'][0]['label'] );
		$this->assertSame( 'meta', $result['refs'][0]['type'] );
		$this->assertSame( array(), $result['unreadable'] );
	}

	public function test_serialized_array_and_scalar(): void {
		$a    = $this->upload();
		$b    = $this->upload();
		$post = $this->post();
		update_post_meta( $post, 'hero', array( 'hero_image_id' => $a ) );
		update_post_meta( $post, 'hero_image', $b );
		$this->assertEqualsCanonicalizing( array( $a, $b ), wp_list_pluck( $this->run_batch()['refs'], 'media_id' ) );
	}

	public function test_corrupt_serialized_and_oversize_are_unreadable(): void {
		$post = $this->post();
		$this->raw_meta( $post, 'bad', 'a:1:{i:0;s:5:"ab";}' );
		$this->raw_meta( $post, 'big', str_repeat( 'a', Planner::READ_LIMIT + 1 ) );
		$result = $this->run_batch();
		$this->assertSame( array(), $result['refs'] );
		$this->assertCount( 2, $result['unreadable'] );
		$this->assertStringContainsString( 'bad', $result['unreadable'][0] );
		$this->assertStringContainsString( 'My post', $result['unreadable'][0] );
		$this->assertStringContainsString( 'big', $result['unreadable'][1] );
	}

	public function test_gallery_shortcode_text_is_not_unreadable(): void {
		$post = $this->post();
		update_post_meta( $post, 'note', '[gallery ids="1,2"]' );
		$this->assertSame( array(), $this->run_batch()['unreadable'] );
	}

	public function test_skipped_keys_give_no_ref(): void {
		$id   = $this->upload();
		$post = $this->post();
		update_post_meta( $post, '_edit_last', $id );
		$this->assertSame( array(), $this->run_batch( $id )['refs'] );
		$this->assertSame( array(), array_filter( $this->run_batch()['refs'], static fn( $r ) => $r['media_id'] === $id ) );
	}

	public function test_trashed_post_label(): void {
		$id   = $this->upload();
		$post = $this->post( array( 'post_status' => 'trash' ) );
		update_post_meta( $post, 'hero_image', $id );
		$this->assertSame( 'Custom field hero_image of “My post” (in trash)', $this->run_batch()['refs'][0]['label'] );
	}

	public function test_batches_of_100_in_order_with_few_queries(): void {
		global $wpdb;
		self::factory()->post->create_many( 250 );
		$meta  = new Meta( new Index(), new Store() );
		$after = 0;
		$sizes = array();
		do {
			$before  = $wpdb->num_queries;
			$result  = $meta->batch( $after, microtime( true ) + 5, array() );
			$sizes[] = $result['done'];
			$this->assertLessThanOrEqual( 5, $wpdb->num_queries - $before );
			$this->assertGreaterThan( $after, $result['next'] );
			$after = $result['next'];
		} while ( ! $result['finished'] );
		$this->assertSame( array( 100, 100, 50 ), array_slice( $sizes, 0, 3 ) );
		$this->assertGreaterThanOrEqual( 250, $meta->total() );
	}
}
