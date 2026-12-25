<?php
/**
 * Hold\Holder::recheck(): re-scan a few chosen files.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use InvalidArgumentException;
use Performant\UnusedMedia\Hold\Holder;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Tests\Fixtures\ScanCase;

require_once __DIR__ . '/Fixtures/ScanCase.php';

/**
 * Real posts and meta; the sources are the default ones.
 */
class RecheckTest extends ScanCase {

	private function upload(): int {
		return self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
	}

	private function post( string $content = '', array $args = array() ): int {
		$defaults = array(
			'post_title'   => 'My post',
			'post_content' => $content,
		);
		return self::factory()->post->create( array_merge( $defaults, $args ) );
	}

	private function raw_meta( int $post, string $key, string $value ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (%d, %s, %s)", $post, $key, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function check( array $ids ): array {
		return ( new Holder( new Index(), new Store(), new Planner() ) )->recheck( $ids );
	}

	private function one( int $id ): array {
		return $this->check( array( $id ) )[ $id ];
	}

	/**
	 * Every content form, in one data set.
	 */
	public static function content_forms(): array {
		return array(
			'block id'        => array( '<!-- wp:image {"id":%d} --><figure></figure><!-- /wp:image -->' ),
			'block mediaId'   => array( '<!-- wp:media-text {"mediaId":%d} --><div></div><!-- /wp:media-text -->' ),
			'gallery ids'     => array( '<!-- wp:gallery {"ids":[%d,99999]} --><figure></figure><!-- /wp:gallery -->' ),
			'class'           => array( '<img class="wp-image-%d" src="x.jpg">' ),
			'gallery code'    => array( '[gallery ids="4000,%d"]' ),
			'gallery include' => array( '[gallery include="%d"]' ),
		);
	}

	/**
	 * Each content form marks the file Used.
	 *
	 * @dataProvider content_forms
	 * @param string $form sprintf format of the post content.
	 */
	public function test_content_forms_are_used( string $form ): void {
		$id = $this->upload();
		$this->post( sprintf( $form, $id ) );
		$got = $this->one( $id );
		$this->assertSame( Store::USED, $got['state'] );
		$this->assertSame( 'My post', $got['place'] );
	}

	public function test_url_of_a_size_and_escaped_url_are_used(): void {
		$id   = $this->upload();
		$meta = wp_get_attachment_metadata( $id );
		$url  = wp_get_upload_dir()['baseurl'] . '/' . dirname( (string) get_post_meta( $id, '_wp_attached_file', true ) ) . '/' . pathinfo( (string) get_post_meta( $id, '_wp_attached_file', true ), PATHINFO_FILENAME ) . '-300x200.jpg';
		$this->assertIsArray( $meta );
		$meta['sizes']['x'] = array( 'file' => basename( $url ) );
		wp_update_attachment_metadata( $id, $meta );
		$this->post( '<img src="' . $url . '">' );
		$this->assertSame( Store::USED, $this->one( $id )['state'] );

		$other = $this->upload();
		$this->post( str_replace( '/', '\\/', wp_get_upload_dir()['baseurl'] . '/' . get_post_meta( $other, '_wp_attached_file', true ) ) );
		$this->assertSame( Store::USED, $this->one( $other )['state'] );
	}

	public function test_meta_forms_are_used(): void {
		$post = $this->post();
		$feat = $this->upload();
		$elem = $this->upload();
		$ser  = $this->upload();
		$list = $this->upload();
		update_post_meta( $post, '_thumbnail_id', $feat );
		$this->raw_meta( $post, '_elementor_data', '[{"id":"a","settings":{"image":{"id":' . $elem . '}}}]' );
		$this->raw_meta( $post, 'hero', maybe_serialize( array( 'image_id' => $ser ) ) );
		$this->raw_meta( $post, 'extra', maybe_serialize( array( 'gallery_ids' => '7,' . $list . ',9' ) ) );
		$this->assertSame( 'Featured image of “My post”', $this->one( $feat )['place'] );
		$this->assertSame( Store::USED, $this->one( $elem )['state'] );
		$this->assertSame( Store::USED, $this->one( $ser )['state'] );
		$this->assertSame( Store::USED, $this->one( $list )['state'] );
	}

	public function test_revision_and_trashed_post_are_used(): void {
		$rev   = $this->upload();
		$trash = $this->upload();
		$post  = $this->post( 'old' );
		wp_insert_post(
			array(
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => $post,
				'post_content' => '<img class="wp-image-' . $rev . '">',
			)
		);
		$this->post( '<img class="wp-image-' . $trash . '">', array( 'post_status' => 'trash' ) );
		$this->assertSame( Store::USED, $this->one( $rev )['state'] );
		$this->assertSame( 'My post (in trash)', $this->one( $trash )['place'] );
	}

	public function test_unused_missing_builder_and_gone(): void {
		$id = $this->upload();
		$this->assertSame( Store::UNUSED, $this->one( $id )['state'] );

		$this->missing = array( $id );
		$this->assertSame( 'missing_file', $this->one( $id )['cause'] );
		$this->missing = array();

		add_filter( 'perfum_untested_builders', static fn() => array( 'Divi' ) );
		$this->assertSame( array( Store::CANT_TELL, 'builder' ), array( $this->one( $id )['state'], $this->one( $id )['cause'] ) );
		remove_all_filters( 'perfum_untested_builders' );

		$this->assertSame( 'gone', $this->one( 999999 )['state'] );
	}

	public function test_attached_file_is_used(): void {
		$post = $this->post();
		$id   = $this->upload();
		wp_update_post(
			array(
				'ID'          => $id,
				'post_parent' => $post,
			)
		);
		$this->assertSame( 'Attached to My post', $this->one( $id )['place'] );
	}

	public function test_corrupt_meta_is_cant_tell_unreadable(): void {
		$id   = $this->upload();
		$stem = (string) preg_replace( '/\.\w+$/', '', (string) get_post_meta( $id, '_wp_attached_file', true ) );
		$this->raw_meta( $this->post(), 'broken', 'a:2:{s:3:"img";s:99:"' . $stem . '";}' );
		$got = $this->one( $id );
		$this->assertSame( array( Store::CANT_TELL, 'unreadable' ), array( $got['state'], $got['cause'] ) );
	}

	public function test_too_many_ids_throw(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->check( range( 1, 21 ) );
	}

	public function test_numbers_in_many_posts_do_not_hide_an_unused_file(): void {
		$id = $this->upload();
		for ( $i = 0; $i < 300; $i++ ) {
			$this->post( 'Room ' . ( $id + 1 ) . ' and ' . $id . ' items, id ' . $id . ',' . $i );
		}
		$this->assertSame( Store::UNUSED, $this->one( $id )['state'] );
	}
}
