<?php
/**
 * SPEC §12 Must never 5 and 6: listing the files with no media entry changes none of them.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

// phpcs:disable WordPress.WP.AlternativeFunctions, Generic.CodeAnalysis.ForLoopWithTestFunctionCall -- the tests build and inspect fixture files directly.

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Orphans\Finder;
use WP_UnitTestCase;

/**
 * Hash and time every file under uploads before and after a listing.
 */
class OrphanFilesUntouchedTest extends WP_UnitTestCase {

	/**
	 * Relative path => md5 and mtime of every file under uploads.
	 *
	 * @param string $base Uploads base directory.
	 * @return array<string,string>
	 */
	private function snapshot( string $base ): array {
		$out   = array();
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $items as $file ) {
			if ( $file->isFile() ) {
				$out[ substr( $file->getPathname(), strlen( $base ) ) ] = md5_file( $file->getPathname() ) . ':' . filemtime( $file->getPathname() );
			}
		}
		ksort( $out );
		return $out;
	}

	public function test_a_full_listing_leaves_every_file_as_it_was() {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( Lifecycle::verify() ) {
			Lifecycle::install();
		}
		$base   = sys_get_temp_dir() . '/perfum-untouched-' . getmypid();
		$filter = static function ( $dirs ) use ( $base ) {
			$dirs['basedir'] = $base;
			return $dirs;
		};
		add_filter( 'upload_dir', $filter );
		wp_mkdir_p( $base . '/2024/05' );
		file_put_contents( $base . '/2024/05/untouched.jpg', 'keep me' );
		touch( $base . '/2024/05/untouched.jpg', 1700000000 );
		$before = $this->snapshot( $base );

		$finder = new Finder( 3 );
		$finder->register( 30 );
		$finder->start();
		for ( $i = 0; $i < 50 && 'running' === Jobs::status( Finder::JOB )['state']; $i++ ) {
			Jobs::run_step( Finder::JOB );
		}
		$this->assertTrue( $finder->status()['finished'] );
		$this->assertSame( $before, $this->snapshot( $base ) );

		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'orphans' ) ); // phpcs:ignore WordPress.DB
		unlink( $base . '/2024/05/untouched.jpg' );
		rmdir( $base . '/2024/05' );
		rmdir( $base . '/2024' );
		rmdir( $base );
		remove_filter( 'upload_dir', $filter );
		delete_option( 'perfum_orphans' );
	}

	public function test_the_source_names_no_file_changing_function() {
		$banned = '/\b(fopen|file_get_contents|md5_file|hash_file|rename|copy|unlink|wp_delete_file|touch|chmod|file_put_contents)\s*\(/';
		$files  = glob( dirname( __DIR__, 2 ) . '/src/Orphans/*.php' );
		$this->assertNotEmpty( $files );
		foreach ( $files as $file ) {
			$code = '';
			foreach ( token_get_all( (string) file_get_contents( $file ) ) as $t ) {
				if ( is_array( $t ) && ! in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
					$code .= $t[1];
				} elseif ( is_string( $t ) ) {
					$code .= $t;
				}
			}
			$this->assertSame( 0, preg_match( $banned, $code ), basename( $file ) . ' uses a function that opens or changes files.' );
		}
	}
}
