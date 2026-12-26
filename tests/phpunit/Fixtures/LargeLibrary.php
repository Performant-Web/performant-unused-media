<?php
/**
 * A large library built with batched inserts: 20,000 media entries and 5,000 posts (SPEC §3 P5, §10).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Tests\Fixtures;

/**
 * Media number i (1..$media) is stored as `perfum-large/lib-i.jpg` with three sizes.
 * Every third media (i % 3 === 0) is used: by a `wp-image-ID` class in one post, or by a size URL in another.
 * Real files exist only for every 100th media; every other unused media is "Can't tell" (missing_file).
 */
final class LargeLibrary {

	public const DIR = 'perfum-large';

	/** Bytes of the big post bodies. */
	public const BIG_BODY = 1000000;

	/**
	 * Media IDs by number (index 0 is media 1).
	 *
	 * @var int[]
	 */
	public array $ids = array();

	/**
	 * Set the size.
	 *
	 * @param int $media Media entries.
	 * @param int $posts Posts.
	 */
	public function __construct( private int $media = 20000, private int $posts = 5000 ) {}

	/**
	 * Insert everything and create the sample files.
	 */
	public function build(): void {
		$this->clean();
		$this->insert_media();
		$this->insert_meta();
		$this->insert_posts();
		$this->create_files();
	}

	/**
	 * What a scan of the library must find.
	 *
	 * @return array{used:int, unused:int, cant_tell:int}
	 */
	public function expected(): array {
		$used  = intdiv( $this->media, 3 );
		$files = intdiv( $this->media, 100 );
		$both  = intdiv( $this->media, 300 );
		return array(
			'used'      => $used,
			'unused'    => $files - $both,
			'cant_tell' => $this->media - $used - ( $files - $both ),
		);
	}

	/**
	 * Remove the fixture's rows and files.
	 */
	public function clean(): void {
		global $wpdb;
		$wpdb->query( "DELETE m FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type = 'attachment'" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type = 'attachment'" ); // phpcs:ignore WordPress.DB
		$dir = self::path();
		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	/**
	 * Absolute folder of the fixture's files.
	 */
	public static function path(): string {
		return wp_get_upload_dir()['basedir'] . '/' . self::DIR;
	}

	/**
	 * Multi-row INSERTs, a chunk at a time.
	 *
	 * @param string     $table   Table.
	 * @param string[]   $columns Columns.
	 * @param \Generator $rows    Rows, ints and strings.
	 * @param int        $chunk   Rows per statement.
	 */
	private function insert( string $table, array $columns, \Generator $rows, int $chunk ): void {
		global $wpdb;
		$formats = '(' . implode( ',', array_map( static fn(): string => '%s', $columns ) ) . ')';
		$batch   = array();
		$flush   = function () use ( &$batch, $table, $columns ): void {
			global $wpdb;
			if ( $batch ) {
				$wpdb->query( "INSERT INTO {$table} (" . implode( ',', $columns ) . ') VALUES ' . implode( ',', $batch ) ); // phpcs:ignore WordPress.DB
				$batch = array();
			}
		};
		foreach ( $rows as $row ) {
			$batch[] = $wpdb->prepare( $formats, $row ); // phpcs:ignore WordPress.DB
			if ( count( $batch ) >= $chunk ) {
				$flush();
			}
		}
		$flush();
	}

	/**
	 * The media rows.
	 */
	private function insert_media(): void {
		global $wpdb;
		$gen = function (): \Generator {
			for ( $i = 1; $i <= $this->media; $i++ ) {
				yield $this->post_row( "lib-$i", '', 'attachment', 'inherit', 'image/jpeg' );
			}
		};
		$this->insert( $wpdb->posts, $this->post_columns(), $gen(), 1000 );
		$this->ids = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' ORDER BY ID ASC" ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * `_wp_attached_file` and `_wp_attachment_metadata` (three sizes) for every media.
	 */
	private function insert_meta(): void {
		global $wpdb;
		$gen = function (): \Generator {
			foreach ( $this->ids as $n => $id ) {
				$name  = self::DIR . '/lib-' . ( $n + 1 );
				$sizes = array();
				foreach ( array( 150, 300, 1024 ) as $px ) {
					$sizes[ "s$px" ] = array(
						'file'     => 'lib-' . ( $n + 1 ) . "-{$px}x{$px}.jpg",
						'width'    => $px,
						'height'   => $px,
						'filesize' => 1000,
					);
				}
				$meta = array(
					'width'    => 2000,
					'height'   => 2000,
					'file'     => $name . '.jpg',
					'filesize' => 5000,
					'sizes'    => $sizes,
				);
				yield array( $id, '_wp_attached_file', $name . '.jpg' );
				yield array( $id, '_wp_attachment_metadata', serialize( $meta ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			}
		};
		$this->insert( $wpdb->postmeta, array( 'post_id', 'meta_key', 'meta_value' ), $gen(), 1000 );
	}

	/**
	 * Posts that use the used media, 50 of them with a 1 MB body.
	 */
	private function insert_posts(): void {
		global $wpdb;
		$base = untrailingslashit( wp_get_upload_dir()['baseurl'] );
		$used = fn( int $j ): int => 3 * $j; // The j-th used media number.
		$gen  = function () use ( $base, $used ): \Generator {
			for ( $k = 1; $k <= $this->posts; $k++ ) {
				$first   = $used( $k );
				$content = '<!-- wp:image --><img class="wp-image-' . $this->ids[ $first - 1 ] . '" src="x.jpg" /><!-- /wp:image -->';
				$second  = $used( $k + 5000 );
				if ( $second <= $this->media ) {
					$content .= '<img src="' . $base . '/' . self::DIR . '/lib-' . $second . '-150x150.jpg" />';
				}
				if ( 0 === $k % 100 ) {
					$content .= '<!-- ' . str_repeat( 'x', self::BIG_BODY ) . ' -->';
				}
				yield $this->post_row( "post-$k", $content, 'post', 'publish', '' );
			}
		};
		$this->insert( $wpdb->posts, $this->post_columns(), $gen(), 200 );
	}

	/**
	 * A real file for every 100th media.
	 */
	private function create_files(): void {
		wp_mkdir_p( self::path() );
		for ( $i = 100; $i <= $this->media; $i += 100 ) {
			file_put_contents( self::path() . "/lib-$i.jpg", 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * The wp_posts columns written.
	 *
	 * @return string[]
	 */
	private function post_columns(): array {
		return array( 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title', 'post_excerpt', 'post_status', 'comment_status', 'ping_status', 'post_password', 'post_name', 'to_ping', 'pinged', 'post_modified', 'post_modified_gmt', 'post_content_filtered', 'post_parent', 'guid', 'menu_order', 'post_type', 'post_mime_type', 'comment_count' );
	}

	/**
	 * One wp_posts row in column order.
	 *
	 * @param string $name    Slug and title.
	 * @param string $content Content.
	 * @param string $type    Post type.
	 * @param string $status  Status.
	 * @param string $mime    MIME type.
	 * @return array<int,int|string>
	 */
	private function post_row( string $name, string $content, string $type, string $status, string $mime ): array {
		$now = '2024-01-01 00:00:00';
		return array( 1, $now, $now, $content, $name, '', $status, 'closed', 'closed', '', $name, '', '', $now, $now, '', 0, home_url( "/?p=$name" ), 0, $type, $mime, 0 );
	}
}
