<?php
/**
 * Tests for the media index.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Scan\Index;
use WP_UnitTestCase;

/**
 * Covers Scan\Index.
 */
class IndexTest extends WP_UnitTestCase {

	private function upload(): int {
		$file = DIR_TESTDATA . '/images/canola.jpg';
		return self::factory()->attachment->create_upload_object( $file );
	}

	public function test_entries_batches_in_id_order(): void {
		$a     = $this->upload();
		$b     = $this->upload();
		$c     = $this->upload();
		$index = new Index();
		$first = $index->entries( $a - 1, 2 );
		$this->assertSame( array( $a, $b ), wp_list_pluck( $first, 'id' ) );
		$this->assertSame( array( $c ), wp_list_pluck( $index->entries( $b, 2 ), 'id' ) );
		$this->assertSame( 3, ( new Index() )->count() );
	}

	public function test_size_is_original_plus_sizes_and_missing_is_flagged(): void {
		$id    = $this->upload();
		$meta  = wp_get_attachment_metadata( $id );
		$dir   = dirname( get_attached_file( $id ) );
		$bytes = filesize( get_attached_file( $id ) );
		foreach ( $meta['sizes'] as $size ) {
			$bytes += filesize( $dir . '/' . $size['file'] );
		}
		$entry = ( new Index() )->entries( 0 )[0];
		$this->assertSame( $bytes, $entry['size'] );
		$this->assertFalse( $entry['missing'] );

		wp_delete_file( get_attached_file( $id ) );
		$this->assertTrue( ( new Index() )->entries( 0 )[0]['missing'] );
	}

	public function test_relative_path_forms(): void {
		$base  = wp_get_upload_dir()['baseurl'];
		$index = new Index();
		$rest  = preg_replace( '#^https?://#', '', $base );
		$root  = wp_parse_url( $base, PHP_URL_PATH );
		foreach ( array( "https://$rest", "http://$rest", "//$rest", $root ) as $prefix ) {
			$this->assertSame( '2024/05/a b.jpg', $index->relative_path( "$prefix/2024/05/a%20b.jpg?x=1#y" ) );
		}
		$this->assertSame( '2024/Ünï.jpg', $index->relative_path( $base . '/2024/' . rawurlencode( 'Ünï' ) . '.jpg' ) );
		$this->assertNull( $index->relative_path( 'https://elsewhere.test/wp-content/uploads/2024/a.jpg' ) );
	}

	public function test_ids_for_paths_matches_sizes_scaled_pdf_and_duplicates(): void {
		$id = $this->upload();
		update_post_meta( $id, '_wp_attached_file', '2024/photo.jpg' );
		$dup = $this->upload();
		update_post_meta( $dup, '_wp_attached_file', '2024/photo.jpg' );
		$scaled = $this->upload();
		update_post_meta( $scaled, '_wp_attached_file', '2024/big-scaled.jpg' );
		$pdf = $this->upload();
		update_post_meta( $pdf, '_wp_attached_file', '2024/doc.pdf' );

		$map = ( new Index() )->ids_for_paths( array( '2024/photo-300x200.jpg', '2024/photo.jpg', '2024/big-1024x768.jpg', '2024/doc-pdf-150x150.jpg', '2024/none.jpg' ) );
		$this->assertEqualsCanonicalizing( array( $id, $dup ), $map['2024/photo-300x200.jpg'] );
		$this->assertEqualsCanonicalizing( array( $id, $dup ), $map['2024/photo.jpg'] );
		$this->assertSame( array( $scaled ), $map['2024/big-1024x768.jpg'] );
		$this->assertSame( array( $pdf ), $map['2024/doc-pdf-150x150.jpg'] );
		$this->assertArrayNotHasKey( '2024/none.jpg', $map );
	}

	public function test_pdf_preview_without_size_suffix_maps_to_the_pdf(): void {
		$pdf = $this->upload();
		update_post_meta( $pdf, '_wp_attached_file', '2024/doc.pdf' );

		$map = ( new Index() )->ids_for_paths( array( '2024/doc-pdf.jpg', '2024/doc-pdf-150x150.jpg' ) );
		$this->assertSame( array( $pdf ), $map['2024/doc-pdf.jpg'] );
		$this->assertSame( array( $pdf ), $map['2024/doc-pdf-150x150.jpg'] );
	}

	public function test_pdf_preview_matches_an_image_named_like_it_and_the_pdf(): void {
		$pdf = $this->upload();
		update_post_meta( $pdf, '_wp_attached_file', '2024/doc.pdf' );
		$image = $this->upload();
		update_post_meta( $image, '_wp_attached_file', '2024/doc-pdf.jpg' );

		$map = ( new Index() )->ids_for_paths( array( '2024/doc-pdf.jpg' ) );
		$this->assertEqualsCanonicalizing( array( $pdf, $image ), $map['2024/doc-pdf.jpg'] );
	}

	public function test_relative_path_accepts_absolute_file_paths(): void {
		$base  = wp_get_upload_dir()['basedir'];
		$index = new Index();
		$this->assertSame( '2024/05/a.jpg', $index->relative_path( $base . '/2024/05/a.jpg' ) );
		$this->assertNull( $index->relative_path( '/elsewhere/wp-content/uploads/2024/a.jpg' ) );
	}

	public function test_attachments_among_drops_pages(): void {
		$att  = $this->upload();
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertSame( array( $att ), ( new Index() )->attachments_among( array( $page, $att ) ) );
		$this->assertSame( array(), ( new Index() )->attachments_among( array() ) );
	}

	public function test_empty_library(): void {
		$index = new Index();
		$this->assertSame( array(), $index->entries( 0 ) );
		$this->assertSame( 0, $index->count() );
	}

	public function test_a_batch_of_500_stays_within_five_queries(): void {
		global $wpdb;
		$ids = self::factory()->attachment->create_many( 500, array( 'post_mime_type' => 'image/jpeg' ) );
		$this->assertCount( 500, $ids );
		$index  = new Index();
		$before = $wpdb->num_queries;
		$this->assertCount( 500, $index->entries( 0, 500 ) );
		$this->assertLessThanOrEqual( 5, $wpdb->num_queries - $before );
	}
}
