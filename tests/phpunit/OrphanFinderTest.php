<?php
/**
 * Orphans\Finder: files in the uploads year/month folders that no media entry owns (SPEC F9).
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
 * Builds fixture folders under the test site's uploads, then lists them.
 */
class OrphanFinderTest extends WP_UnitTestCase {

	/**
	 * A private uploads folder for this test.
	 *
	 * @var string
	 */
	private string $base = '';

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( Lifecycle::verify() ) {
			Lifecycle::install();
		}
		$this->base = sys_get_temp_dir() . '/perfum-orphans-' . getmypid();
		wp_mkdir_p( $this->base );
		add_filter( 'upload_dir', array( $this, 'private_uploads' ) );
		$this->wipe();
		$this->clean_db();
		delete_option( 'perfum_orphans' );
		delete_option( 'perfum_lock_orphans' );
	}

	/**
	 * Point uploads at a folder only this test writes to.
	 *
	 * @param array<string,mixed> $dirs Upload dirs.
	 * @return array<string,mixed>
	 */
	public function private_uploads( $dirs ) {
		$dirs['basedir'] = $this->base;
		return $dirs;
	}

	public function tear_down() {
		remove_all_filters( 'perfum_orphan_ignored_folders' );
		remove_all_actions( 'perfum_orphans_step' );
		Jobs::unschedule( Finder::JOB );
		delete_option( 'perfum_orphans' );
		$this->wipe();
		rmdir( $this->base );
		remove_filter( 'upload_dir', array( $this, 'private_uploads' ) );
		$this->clean_db();
		parent::tear_down();
	}

	private function clean_db(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'orphans' ) ); // phpcs:ignore WordPress.DB
	}

	private function wipe(): void {
		foreach ( array( '2024', '2023', 'other-plugin' ) as $dir ) {
			$this->rm( $this->base . '/' . $dir );
		}
	}

	private function rm( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		chmod( $path, 0755 );
		foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $n ) {
			$this->rm( $path . '/' . $n );
		}
		rmdir( $path );
	}

	private function put( string $rel, string $body = 'x' ): void {
		wp_mkdir_p( dirname( $this->base . '/' . $rel ) );
		file_put_contents( $this->base . '/' . $rel, $body );
	}

	/**
	 * Run a listing to the end.
	 *
	 * @param Finder|null $finder The finder (default limits).
	 */
	private function list_all( ?Finder $finder = null ): Finder {
		$finder = $finder ?? new Finder();
		$finder->register( 30 );
		$this->assertTrue( $finder->start() );
		for ( $i = 0; $i < 200 && 'running' === Jobs::status( Finder::JOB )['state']; $i++ ) {
			Jobs::run_step( Finder::JOB );
		}
		return $finder;
	}

	/**
	 * Paths of the last listing, sorted.
	 *
	 * @return string[]
	 */
	private function paths(): array {
		global $wpdb;
		$paths = $wpdb->get_col( 'SELECT path FROM ' . Lifecycle::table( 'orphans' ) ); // phpcs:ignore WordPress.DB
		sort( $paths, SORT_STRING );
		return $paths;
	}

	public function test_lists_unowned_files_with_size_and_date() {
		$this->put( '2024/05/stray.jpg', 'abcd' );
		$finder = $this->list_all();
		$this->assertSame( array( '2024/05/stray.jpg' ), $this->paths() );
		global $wpdb;
		$row = $wpdb->get_row( 'SELECT * FROM ' . Lifecycle::table( 'orphans' ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( '4', $row->size );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', filemtime( $this->base . '/2024/05/stray.jpg' ) ), $row->modified );
		$this->assertSame( 'unreferenced', $row->state );
		$this->assertSame( (string) $finder->status()['scan_id'], $row->scan_id );
		$this->assertTrue( $finder->status()['finished'] );
	}

	public function test_owned_files_and_sizes_are_not_listed() {
		foreach ( array( 'a.jpg', 'a-150x150.jpg', 'a-scaled.jpg', 'a-orig.jpg', 'a-old-100x100.jpg', 'stray.jpg' ) as $f ) {
			$this->put( '2024/05/' . $f );
		}
		$id = self::factory()->attachment->create( array( 'file' => '2024/05/a-scaled.jpg' ) );
		update_post_meta( $id, '_wp_attached_file', '2024/05/a-scaled.jpg' );
		update_post_meta(
			$id,
			'_wp_attachment_metadata',
			array(
				'file'           => '2024/05/a-scaled.jpg',
				'original_image' => 'a.jpg',
				'sizes'          => array( 'thumbnail' => array( 'file' => 'a-150x150.jpg' ) ),
			)
		);
		update_post_meta( $id, '_wp_attachment_backup_sizes', array( 'thumbnail-orig' => array( 'file' => 'a-old-100x100.jpg' ) ) );
		$this->put( '2024/05/a-orig.jpg' );
		$this->list_all();
		$this->assertSame( array( '2024/05/a-orig.jpg', '2024/05/stray.jpg' ), $this->paths() );
	}

	public function test_only_year_month_folders_are_read() {
		$this->put( '2024/05/ok.jpg' );
		$this->put( 'other-plugin/x.jpg' );
		$this->put( '2024/05/sub/deep.jpg' );
		$this->put( '2024/05/.hidden' );
		$this->put( '2023/04/skipped.jpg' );
		$this->put( '2024/05/target.jpg' );
		symlink( $this->base . '/2024/05/target.jpg', $this->base . '/2024/05/link.jpg' );
		add_filter( 'perfum_orphan_ignored_folders', static fn() => array( '2023/04' ) );
		$this->list_all();
		$this->assertSame( array( '2024/05/ok.jpg', '2024/05/target.jpg' ), $this->paths() );
	}

	public function test_names_with_spaces_and_non_latin_characters_are_exact() {
		$names = array( 'my photo.jpg', 'écran-été.jpg', '写真.jpg' );
		foreach ( $names as $n ) {
			$this->put( '2024/05/' . $n );
		}
		$this->list_all();
		$expected = array_map( static fn( $n ) => '2024/05/' . $n, $names );
		sort( $expected, SORT_STRING );
		$this->assertSame( $expected, $this->paths() );
	}

	/**
	 * Runs as root too: the folder is unreadable by decree, not by mode, so this case never skips.
	 */
	public function test_unreadable_folder_is_named_and_the_rest_listed_as_root() {
		$this->put( '2024/04/locked.jpg' );
		$this->put( '2024/05/open.jpg' );
		$finder = new class() extends Finder {
			protected function read_folder( string $path ) {
				return str_ends_with( $path, '/2024/04' ) ? false : parent::read_folder( $path );
			}
		};
		$this->list_all( $finder );
		$this->assertSame( array( '2024/04' ), $finder->status()['unreadable'] );
		$this->assertSame( 1, $finder->status()['unreadable_count'] );
		$this->assertSame( array( '2024/05/open.jpg' ), $this->paths() );
	}

	public function test_unreadable_folder_is_named_and_the_rest_listed() {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Running as root: chmod 000 does not make a folder unreadable.' );
		}
		$this->put( '2024/04/locked.jpg' );
		$this->put( '2024/05/open.jpg' );
		chmod( $this->base . '/2024/04', 0000 );
		$finder = $this->list_all();
		chmod( $this->base . '/2024/04', 0755 );
		$this->assertSame( array( '2024/04' ), $finder->status()['unreadable'] );
		$this->assertSame( 1, $finder->status()['unreadable_count'] );
		$this->assertSame( array( '2024/05/open.jpg' ), $this->paths() );
	}

	public function test_batches_are_limited_and_the_job_finishes() {
		for ( $i = 0; $i < 25; $i++ ) {
			$this->put( sprintf( '2024/0%d/f%02d.jpg', 1 + $i % 3, $i ) );
		}
		$finder = new Finder( 10 );
		$finder->register( 30 );
		$finder->start();
		$done = 0;
		for ( $i = 0; $i < 50 && 'running' === Jobs::status( Finder::JOB )['state']; $i++ ) {
			Jobs::run_step( Finder::JOB );
			$now = Jobs::status( Finder::JOB )['done'];
			$this->assertLessThanOrEqual( 10, $now - $done );
			$done = $now;
		}
		$this->assertTrue( $finder->status()['finished'] );
		$this->assertCount( 25, $this->paths() );
	}

	public function test_cancel_stops_after_the_current_step() {
		for ( $i = 0; $i < 12; $i++ ) {
			$this->put( sprintf( '2024/05/f%02d.jpg', $i ) );
		}
		$finder = new Finder( 5 );
		$finder->register( 30 );
		$finder->start();
		Jobs::run_step( Finder::JOB ); // Purge.
		Jobs::run_step( Finder::JOB );
		$this->assertTrue( $finder->cancel() );
		Jobs::run_step( Finder::JOB );
		$this->assertSame( 'cancelled', $finder->status()['state'] );
		$this->assertLessThan( 12, count( $this->paths() ) );
	}

	public function test_a_failed_step_resumes_without_duplicates() {
		for ( $i = 0; $i < 12; $i++ ) {
			$this->put( sprintf( '2024/05/f%02d.jpg', $i ) );
		}
		$calls = 0;
		add_action(
			'perfum_orphans_step',
			static function () use ( &$calls ) {
				if ( 2 === ++$calls ) {
					throw new \RuntimeException( 'boom' );
				}
			}
		);
		$finder = $this->list_all( new Finder( 5 ) );
		$this->assertSame( 'failed', $finder->status()['state'] );
		$this->assertTrue( $finder->resume() );
		for ( $i = 0; $i < 50 && 'running' === Jobs::status( Finder::JOB )['state']; $i++ ) {
			Jobs::run_step( Finder::JOB );
		}
		$this->assertTrue( $finder->status()['finished'] );
		$paths = $this->paths();
		$this->assertCount( 12, $paths );
		$this->assertSame( $paths, array_values( array_unique( $paths ) ) );
	}

	public function test_a_second_listing_replaces_the_first() {
		$this->put( '2024/05/one.jpg' );
		$first = $this->list_all()->status()['scan_id'];
		$this->put( '2024/05/two.jpg' );
		$second = $this->list_all()->status()['scan_id'];
		$this->assertGreaterThan( $first, $second );
		global $wpdb;
		$ids = $wpdb->get_col( 'SELECT DISTINCT scan_id FROM ' . Lifecycle::table( 'orphans' ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( array( (string) $second ), $ids );
		$this->assertCount( 2, $this->paths() );
	}

	public function test_starting_while_running_is_refused() {
		$finder = new Finder();
		$finder->register( 30 );
		$finder->start();
		$this->assertWPError( $finder->start() );
	}
}
