<?php
/**
 * SPEC §12 Must never 5 and 6: a scan, hold and restore leave every file in uploads as it was.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

use Performant\UnusedMedia\Tests\Fixtures\RefPhase;
use Performant\UnusedMedia\Tests\Fixtures\DeleteCase;

require_once __DIR__ . '/Fixtures/DeleteCase.php';

/**
 * Hash every file under uploads before and after.
 */
class FilesUntouchedTest extends DeleteCase {

	/**
	 * Relative path => md5 of every file under uploads, sorted by path.
	 *
	 * @return array<string,string>
	 */
	private function hashes(): array {
		$base  = wp_upload_dir()['basedir'];
		$out   = array();
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $items as $file ) {
			if ( $file->isFile() ) {
				$out[ substr( $file->getPathname(), strlen( $base ) ) ] = md5_file( $file->getPathname() );
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Attachment fields a scan, hold or restore must not change.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array<int,array<string,string>>
	 */
	private function records( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			clean_post_cache( $id );
			$post       = get_post( $id );
			$out[ $id ] = array(
				'post_modified' => $post->post_modified,
				'guid'          => $post->guid,
				'attached'      => (string) get_post_meta( $id, '_wp_attached_file', true ),
			);
		}
		return $out;
	}

	public function test_scan_hold_and_restore_leave_uploads_untouched(): void {
		$images = $this->media( 4 );
		$bits   = wp_upload_bits( 'brochure.pdf', null, "%PDF-1.4\n%fixture\n" );
		$pdf    = self::factory()->attachment->create_upload_object( $bits['file'] );
		$odd    = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$ids    = array_merge( $images, array( $pdf, $odd ) );
		$this->assertNotEmpty( $this->files( $images[0] ) );

		$dir = wp_upload_dir()['basedir'];
		wp_mkdir_p( $dir . '/some-other-plugin' );
		file_put_contents( $dir . '/some-other-plugin/cache.dat', 'not ours' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$weird = $dir . '/ünïcode имя файла 日本.jpg';
		copy( DIR_TESTDATA . '/images/canola.jpg', $weird );

		RefPhase::$ids = array( $images[0], $images[1] );
		$before        = $this->hashes();
		$records       = $this->records( $ids );
		$this->assertArrayHasKey( '/some-other-plugin/cache.dat', $before );
		$this->assertArrayHasKey( '/ünïcode имя файла 日本.jpg', $before );

		$this->scan();
		$unused = array( $images[2], $images[3], $pdf, $odd );
		$held   = $this->call( '/hold', $unused )->get_data()['held'];
		$this->assertNotEmpty( $held );
		$this->call( '/restore', $held );

		$after = $this->hashes();
		$this->assertSame( array_keys( $before ), array_keys( $after ) );
		$this->assertSame( $before, $after );
		$this->assertSame( $records, $this->records( $ids ) );
	}
}
