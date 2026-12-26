<?php
/**
 * Sources\Content: media used in post content.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Sources\Content;
use WP_UnitTestCase;

/**
 * Calls batch() directly on fixture posts.
 */
class ContentTest extends WP_UnitTestCase {

	private function upload( string $file = '' ): int {
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		if ( '' !== $file ) {
			update_post_meta( $id, '_wp_attached_file', $file );
		}
		return $id;
	}

	private function post( string $content, array $args = array() ): int {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_title'   => 'My post',
					'post_content' => $content,
				),
				$args
			)
		);
	}

	private function run_batch( int $after = 0, ?float $deadline = null ): array {
		$content = new Content( new Index(), new Store() );
		return $content->batch( $after, $deadline ?? microtime( true ) + 5, array() );
	}

	private function pairs( array $result ): array {
		return array_map( static fn( $r ) => array( $r['media_id'], $r['source_id'], $r['label'], $r['type'] ), $result['refs'] );
	}

	public function test_block_id_gives_ref_with_title(): void {
		$id   = $this->upload();
		$post = $this->post( "<!-- wp:image {\"id\":$id} --><figure></figure><!-- /wp:image -->" );
		$this->assertSame( array( array( $id, $post, 'My post', 'content' ) ), $this->pairs( $this->run_batch() ) );
	}

	public function test_nested_block_media_id_and_ids_list(): void {
		$a    = $this->upload();
		$b    = $this->upload();
		$c    = $this->upload();
		$post = $this->post( "<!-- wp:group --><div><!-- wp:media-text {\"mediaId\":$a} /--><!-- wp:gallery {\"ids\":[$b,$c]} /--></div><!-- /wp:group -->" );
		$refs = $this->run_batch()['refs'];
		$this->assertEqualsCanonicalizing( array( $a, $b, $c ), wp_list_pluck( $refs, 'media_id' ) );
		$this->assertSame( array( $post ), array_values( array_unique( wp_list_pluck( $refs, 'source_id' ) ) ) );
	}

	public function test_classic_class_and_gallery_shortcode(): void {
		$a = $this->upload();
		$b = $this->upload();
		$c = $this->upload();
		$this->post( "<img class=\"alignleft wp-image-$a\" src=\"x\"> [gallery ids=\"$b,$c\"]" );
		$this->assertEqualsCanonicalizing( array( $a, $b, $c ), wp_list_pluck( $this->run_batch()['refs'], 'media_id' ) );
	}

	public function test_urls_resized_schemes_and_root_relative(): void {
		$id   = $this->upload( '2026/12/photo.jpg' );
		$base = wp_get_upload_dir()['baseurl'];
		$rest = preg_replace( '#^https?://#', '', $base );
		$root = wp_parse_url( $base, PHP_URL_PATH );
		foreach ( array( "$base/2026/12/photo-300x200.jpg", "http://$rest/2026/12/photo.jpg", "$root/2026/12/photo.jpg" ) as $url ) {
			$this->post( "<p><img src=\"$url\"></p>" );
		}
		$this->post( 'a {"url":"' . str_replace( '/', '\\/', "$base/2026/12/photo.jpg" ) . '"}' );
		$refs = $this->run_batch()['refs'];
		$this->assertCount( 4, $refs );
		$this->assertSame( array( $id ), array_values( array_unique( wp_list_pluck( $refs, 'media_id' ) ) ) );
	}

	public function test_space_and_non_latin_names(): void {
		$a    = $this->upload( '2026/12/my photo.jpg' );
		$b    = $this->upload( '2026/12/фото.jpg' );
		$base = wp_get_upload_dir()['baseurl'];
		$this->post( "<img src=\"$base/2026/12/my%20photo.jpg\"> <img src=\"$base/2026/12/" . rawurlencode( 'фото' ) . '.jpg">' );
		$this->assertEqualsCanonicalizing( array( $a, $b ), wp_list_pluck( $this->run_batch()['refs'], 'media_id' ) );
	}

	public function test_revision_draft_and_trash_are_labelled(): void {
		$id   = $this->upload();
		$html = "<img class=\"wp-image-$id\">";
		$page = $this->post( 'none' );
		wp_insert_post(
			array(
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => $page,
				'post_title'   => 'r',
				'post_content' => $html,
				'post_name'    => "$page-revision-v1",
			)
		);
		$draft = $this->post( $html, array( 'post_status' => 'draft' ) );
		$trash = $this->post( $html, array( 'post_status' => 'trash' ) );
		$by    = array();
		foreach ( $this->run_batch()['refs'] as $ref ) {
			$by[ $ref['source_id'] ] = $ref['label'];
		}
		$this->assertSame( 'My post (revision)', $by[ $page ] );
		$this->assertSame( 'My post (draft)', $by[ $draft ] );
		$this->assertSame( 'My post (in trash)', $by[ $trash ] );
	}

	public function test_block_id_of_a_page_gives_no_ref(): void {
		$page = $this->post( 'x', array( 'post_type' => 'page' ) );
		$this->post( "<!-- wp:image {\"id\":$page} /-->" );
		$this->assertSame( array(), $this->run_batch()['refs'] );
	}

	public function test_over_read_limit_is_unreadable_and_1_5_mb_is_read(): void {
		$id  = $this->upload();
		$pad = str_repeat( 'a', 1500000 );
		$ok  = $this->post( "<img class=\"wp-image-$id\">$pad" );
		$big = $this->post( "<img class=\"wp-image-$id\">" . str_repeat( 'a', Planner::READ_LIMIT ), array( 'post_title' => 'Big' ) );
		$r   = $this->run_batch();
		$this->assertSame( array( $ok ), wp_list_pluck( $r['refs'], 'source_id' ) );
		$this->assertSame( array( "Content of “Big” (ID $big) is over 2 MB" ), $r['unreadable'] );
	}

	public function test_batches_of_100_ascending_with_at_most_4_queries(): void {
		global $wpdb;
		$ids = self::factory()->post->create_many( 250 );
		$all = ( new Content( new Index(), new Store() ) )->total();
		$this->assertGreaterThanOrEqual( 250, $all );
		$after = 0;
		$seen  = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$before = $wpdb->num_queries;
			$r      = $this->run_batch( $after );
			$this->assertLessThanOrEqual( 4, $wpdb->num_queries - $before );
			$this->assertLessThanOrEqual( 100, $r['done'] );
			$this->assertGreaterThan( $after, $r['next'] );
			$after  = $r['next'];
			$seen[] = $r['done'];
			if ( $r['finished'] ) {
				break;
			}
		}
		$this->assertSame( $all, array_sum( $seen ) );
		$this->assertSame( (int) ceil( $all / 100 ) + ( 0 === $all % 100 ? 1 : 0 ), count( $seen ) );
		$this->assertContains( max( $ids ), array( $after ) );
	}

	/**
	 * The costly case: revisions (which prime their parents) and upload URLs plus wp-image classes (which look up paths).
	 */
	public function test_budget_holds_for_revisions_and_upload_urls(): void {
		global $wpdb;
		$base    = wp_get_upload_dir()['baseurl'];
		$uploads = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$uploads[] = $this->upload( "2026/12/photo-$i.jpg" );
		}
		$parents = array();
		$mine    = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$parents[] = $this->post( 'parent' );
			$mine[]    = end( $parents );
		}
		for ( $i = 0; $i < 30; $i++ ) {
			$n      = $i % 10;
			$mine[] = wp_insert_post(
				array(
					'post_type'    => 'revision',
					'post_status'  => 'inherit',
					'post_parent'  => $parents[ $n ],
					'post_title'   => 'r',
					'post_content' => "<img class=\"wp-image-{$uploads[$n]}\" src=\"$base/2026/12/photo-$n.jpg\">",
					'post_name'    => "{$parents[$n]}-revision-$i",
				)
			);
		}
		for ( $i = 0; $i < 60; $i++ ) {
			$n      = $i % 10;
			$mine[] = $this->post( "<figure><img class=\"wp-image-{$uploads[$n]}\" src=\"$base/2026/12/photo-$n-300x200.jpg\"><img src=\"$base/2026/12/photo-$n.jpg\"></figure>" );
		}
		// A fresh request has no cached parents; without this the factory's cache hides a missing prime.
		foreach ( $parents as $parent ) {
			clean_post_cache( $parent );
		}
		// Start just before this test's first post, so other posts in the database cannot shift the window.
		$before  = $wpdb->num_queries;
		$r       = $this->run_batch( min( $mine ) - 1 );
		$queries = $wpdb->num_queries - $before;
		$this->assertLessThanOrEqual( 4, $queries, sprintf( 'measured %d queries', $queries ) );
		$this->assertSame( count( $mine ), $r['done'] );
		$found = array_filter( $r['refs'], static fn( array $ref ): bool => in_array( $ref['source_id'], $mine, true ) );
		$this->assertEqualsCanonicalizing( $uploads, array_values( array_unique( wp_list_pluck( $found, 'media_id' ) ) ) );
	}

	public function test_passed_deadline_stops_after_current_post(): void {
		self::factory()->post->create_many( 5 );
		$r = $this->run_batch( 0, microtime( true ) - 1 );
		$this->assertSame( 1, $r['done'] );
		$this->assertFalse( $r['finished'] );
	}
}
