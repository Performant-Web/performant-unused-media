<?php
/**
 * Orphans\References: the state and places of each listed file (SPEC F9).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests;

// phpcs:disable WordPress.WP.AlternativeFunctions -- the tests build fixture files directly.

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Orphans\Finder;
use Performant\UnusedMedia\Orphans\References;
use WP_UnitTestCase;

/**
 * Lists fixture files, runs the references phases and reads the rows back.
 */
class OrphanReferencesTest extends WP_UnitTestCase {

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
		$this->base = sys_get_temp_dir() . '/perfum-orphan-refs-' . getmypid();
		wp_mkdir_p( $this->base . '/2024/05' );
		add_filter( 'upload_dir', array( $this, 'private_uploads' ) );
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
		remove_all_filters( 'perfum_untested_builders' );
		Jobs::unschedule( Finder::JOB );
		delete_option( 'perfum_orphans' );
		foreach ( glob( $this->base . '/2024/05/*' ) as $f ) {
			unlink( $f );
		}
		rmdir( $this->base . '/2024/05' );
		rmdir( $this->base . '/2024' );
		rmdir( $this->base );
		remove_filter( 'upload_dir', array( $this, 'private_uploads' ) );
		$this->clean_db();
		parent::tear_down();
	}

	private function clean_db(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table( 'orphans' ) ); // phpcs:ignore WordPress.DB
	}

	private function url( string $name ): string {
		return wp_get_upload_dir()['baseurl'] . '/2024/05/' . $name;
	}

	/**
	 * Create the listed files, run the job to its end.
	 *
	 * @param string[]        $files      File names in 2024/05.
	 * @param References|null $references          Reader.
	 * @param bool            $resume_after_failure Resume the job whenever a step throws.
	 */
	private function run_job( array $files, ?References $references = null, bool $resume_after_failure = false ): Finder {
		foreach ( $files as $f ) {
			file_put_contents( $this->base . '/2024/05/' . $f, 'x' );
		}
		$finder = new Finder( 2000, $references );
		$finder->register( 30 );
		$this->assertTrue( $finder->start() );
		for ( $i = 0, $state = 'running'; $i < 300 && 'running' === $state; $i++ ) {
			Jobs::run_step( Finder::JOB );
			$state = Jobs::status( Finder::JOB )['state'];
			if ( $resume_after_failure && 'failed' === $state ) {
				Jobs::resume( Finder::JOB );
				$state = 'running';
			}
		}
		$this->assertSame( 'done', Jobs::status( Finder::JOB )['state'], (string) Jobs::status( Finder::JOB )['error'] );
		return $finder;
	}

	private function row( string $name ): object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Lifecycle::table( 'orphans' ) . ' WHERE path = %s', '2024/05/' . $name ) ); // phpcs:ignore WordPress.DB
		$this->assertNotNull( $row, $name );
		return $row;
	}

	public function test_a_published_post_makes_the_file_referenced_with_its_label() {
		wp_insert_post(
			array(
				'post_title'   => 'Home',
				'post_status'  => 'publish',
				'post_content' => '<img src="' . $this->url( 'a.jpg' ) . '">',
			)
		);
		$this->run_job( array( 'a.jpg' ) );
		$row = $this->row( 'a.jpg' );
		$this->assertSame( 'referenced', $row->state );
		$this->assertSame( '', $row->cause );
		$this->assertSame( array( 'Post: Home' ), json_decode( $row->places, true ) );
		$this->assertSame( '1', $row->places_count );
	}

	public function test_draft_trash_and_revision_count() {
		wp_insert_post(
			array(
				'post_title'   => 'Draft',
				'post_status'  => 'draft',
				'post_content' => $this->url( 'd.jpg' ),
			)
		);
		wp_insert_post(
			array(
				'post_title'   => 'Gone',
				'post_status'  => 'trash',
				'post_content' => $this->url( 't.jpg' ),
			)
		);
		$parent = self::factory()->post->create( array( 'post_title' => 'Parent' ) );
		wp_insert_post(
			array(
				'post_title'   => 'Parent',
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => $parent,
				'post_content' => $this->url( 'r.jpg' ),
			)
		);
		$this->run_job( array( 'd.jpg', 't.jpg', 'r.jpg' ) );
		$this->assertSame( array( 'Post: Draft (draft)' ), json_decode( $this->row( 'd.jpg' )->places, true ) );
		$this->assertSame( array( 'Post: Gone (in trash)' ), json_decode( $this->row( 't.jpg' )->places, true ) );
		$this->assertSame( 'referenced', $this->row( 'r.jpg' )->state );
	}

	public function test_json_meta_option_and_widget_are_read() {
		$post = self::factory()->post->create( array( 'post_title' => 'Built' ) );
		add_post_meta( $post, '_elementor_data', wp_slash( wp_json_encode( array( array( 'settings' => array( 'image' => array( 'url' => $this->url( 'e.jpg' ) ) ) ) ) ) ) );
		update_option( 'perfumtest_ser', array( 'logo' => $this->url( 'o.jpg' ) ) );
		update_option( 'widget_text', array( 2 => array( 'text' => '<img src="' . $this->url( 'w.jpg' ) . '">' ) ) );
		$this->run_job( array( 'e.jpg', 'o.jpg', 'w.jpg' ) );
		$this->assertSame( array( 'Post meta _elementor_data on Built' ), json_decode( $this->row( 'e.jpg' )->places, true ) );
		$this->assertSame( array( 'Option perfumtest_ser' ), json_decode( $this->row( 'o.jpg' )->places, true ) );
		$this->assertSame( 'referenced', $this->row( 'w.jpg' )->state );
		delete_option( 'perfumtest_ser' );
		delete_option( 'widget_text' );
	}

	public function test_a_size_suffix_does_not_widen_the_match() {
		wp_insert_post(
			array(
				'post_title'   => 'P',
				'post_status'  => 'publish',
				'post_content' => $this->url( 'x.jpg' ),
			)
		);
		$this->run_job( array( 'x-300x200.jpg', 'x.jpg' ) );
		$this->assertSame( 'unreferenced', $this->row( 'x-300x200.jpg' )->state );
		$this->assertSame( 'referenced', $this->row( 'x.jpg' )->state );
	}

	public function test_a_file_nothing_mentions_is_unreferenced() {
		$this->run_job( array( 'lonely.jpg' ) );
		$row = $this->row( 'lonely.jpg' );
		$this->assertSame( 'unreferenced', $row->state );
		$this->assertSame( 'Checked: post content, post meta, options and widgets.', $row->cause );
	}

	public function test_an_untested_builder_makes_it_cant_tell() {
		add_filter( 'perfum_untested_builders', static fn() => array( 'Bricks' ) );
		$this->run_job( array( 'lonely.jpg' ) );
		$row = $this->row( 'lonely.jpg' );
		$this->assertSame( 'cant_tell', $row->state );
		$this->assertStringContainsString( 'Bricks', $row->cause );
	}

	public function test_a_value_that_does_not_decode_makes_it_cant_tell() {
		$post = self::factory()->post->create( array( 'post_title' => 'Broken' ) );
		add_post_meta( $post, 'bad_field', wp_slash( '{"x":"' . $this->url( 'z.jpg' ) . '", broken' ) );
		$this->run_job( array( 'lonely.jpg' ) );
		$row = $this->row( 'lonely.jpg' );
		$this->assertSame( 'cant_tell', $row->state );
		$this->assertStringContainsString( 'Could not read: Post meta bad_field', $row->cause );
	}

	public function test_small_step_limits_are_kept_and_places_are_capped() {
		$ids = self::factory()->post->create_many( 25, array( 'post_content' => $this->url( 'many.jpg' ) ) );
		$this->assertCount( 25, $ids );
		$limits = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$limits ) {
				if ( preg_match( '/post_content LIKE.*LIMIT (\d+)$/s', $sql, $m ) ) {
					$limits[] = (int) $m[1];
				}
				return $sql;
			}
		);
		$small = new References(
			array(
				'posts'   => 3,
				'meta'    => 2,
				'options' => 2,
			)
		);
		$this->run_job( array( 'many.jpg' ), $small );
		$this->assertNotEmpty( $limits );
		$this->assertSame( array( 3 ), array_unique( $limits ) );
		$row = $this->row( 'many.jpg' );
		$this->assertSame( 'referenced', $row->state );
		$this->assertSame( '25', $row->places_count );
		$this->assertCount( References::MAX_PLACES, json_decode( $row->places, true ) );
	}

	/**
	 * A batch that fails part-way through storing places must not count its places twice on resume.
	 */
	public function test_a_resumed_batch_does_not_count_a_place_twice() {
		wp_insert_post(
			array(
				'post_title'   => 'Home',
				'post_status'  => 'publish',
				'post_content' => $this->url( 'a.jpg' ) . ' ' . $this->url( 'b.jpg' ),
			)
		);
		$table  = Lifecycle::table( 'orphans' );
		$writes = 0;
		$fail   = static function ( $sql ) use ( &$writes, $table ) {
			if ( 0 === strpos( $sql, 'UPDATE `' . $table . '` SET `places`' ) && 2 === ++$writes ) {
				throw new \RuntimeException( 'simulated failure' );
			}
			return $sql;
		};
		add_filter( 'query', $fail );
		$this->run_job( array( 'a.jpg', 'b.jpg' ), null, true );
		remove_filter( 'query', $fail );
		foreach ( array( 'a.jpg', 'b.jpg' ) as $name ) {
			$row = $this->row( $name );
			$this->assertSame( 'referenced', $row->state );
			$this->assertSame( '1', $row->places_count, $name );
			$this->assertSame( array( 'Post: Home' ), json_decode( $row->places, true ), $name );
		}
	}
}
