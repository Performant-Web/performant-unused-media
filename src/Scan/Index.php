<?php
/**
 * The media index: lists media entries and maps found URLs, paths and IDs to them (SPEC §9 component 2).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Scan;

use RuntimeException;

/**
 * Reads only. Built once per scan step, so the uploads location is read once.
 */
final class Index {

	/**
	 * Uploads base URL, without a trailing slash.
	 *
	 * @var string
	 */
	private string $base_url;

	/**
	 * Uploads base directory, without a trailing slash.
	 *
	 * @var string
	 */
	private string $base_dir;

	/**
	 * Read the current site's uploads location.
	 */
	public function __construct() {
		$uploads        = wp_get_upload_dir();
		$this->base_url = untrailingslashit( (string) $uploads['baseurl'] );
		$this->base_dir = untrailingslashit( (string) $uploads['basedir'] );
	}

	/**
	 * Number of media entries (the scan's progress total).
	 */
	public function count(): int {
		global $wpdb;
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->check_error();
		return (int) $count;
	}

	/**
	 * One batch of media entries after the given ID, ascending.
	 *
	 * @param int $after_id Continue after this ID (0 for the first batch).
	 * @param int $limit    Most entries to return.
	 * @return array<int, array{id:int, parent:int, file:string, size:int, missing:bool}>
	 */
	public function entries( int $after_id, int $limit = 500 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID, post_parent FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d ORDER BY ID ASC LIMIT %d",
				$after_id,
				max( 1, $limit )
			)
		);
		$this->check_error();
		if ( ! $rows ) {
			return array();
		}
		update_meta_cache( 'post', wp_list_pluck( $rows, 'ID' ) );

		$entries = array();
		foreach ( $rows as $row ) {
			$id        = (int) $row->ID;
			$file      = get_post_meta( $id, '_wp_attached_file', true );
			$path      = get_attached_file( $id );
			$entries[] = array(
				'id'      => $id,
				'parent'  => (int) $row->post_parent,
				'file'    => is_string( $file ) ? $file : '',
				'size'    => $this->total_size( $id, is_string( $file ) ? $file : '' ),
				'missing' => ! $path || ! file_exists( $path ),
			);
		}
		return $entries;
	}

	/**
	 * Which of the given IDs are media entries.
	 *
	 * @param int[] $ids Candidate IDs.
	 * @return int[]
	 */
	public function attachments_among( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql   = "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID IN ({$marks})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->get_col( $wpdb->prepare( $sql, $ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$this->check_error();
		return array_map( 'intval', $found );
	}

	/**
	 * The path under uploads for a found URL or file path; null when it is not under uploads.
	 *
	 * @param string $url_or_path An uploads URL (any scheme form, or root-relative) or a file path.
	 */
	public function relative_path( string $url_or_path ): ?string {
		$value = trim( $url_or_path );
		$value = (string) preg_replace( '/[?#].*$/', '', $value );

		$prefixes = array( $this->base_dir . '/' );
		$parts    = wp_parse_url( $this->base_url );
		$host     = $parts['host'] ?? '';
		$base     = ( $parts['path'] ?? '' ) . '/';
		if ( preg_match( '#^(?:https?:)?//#i', $value ) ) {
			$value    = (string) preg_replace( '#^(?:https?:)?//#i', '//', $value );
			$prefixes = array( '//' . $host . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . $base );
		} elseif ( str_starts_with( $value, '/' ) ) {
			$prefixes[] = $base;
		}
		foreach ( $prefixes as $prefix ) {
			if ( 0 === stripos( $value, $prefix ) && strlen( $value ) > strlen( $prefix ) ) {
				return rawurldecode( substr( $value, strlen( $prefix ) ) );
			}
		}
		return null;
	}

	/**
	 * Every media ID each relative path matches, counting a size suffix as the original.
	 *
	 * @param string[] $paths Paths under uploads.
	 * @return array<string, int[]> Path => IDs (paths with no match are absent).
	 */
	public function ids_for_paths( array $paths ): array {
		global $wpdb;
		$candidates = array();
		foreach ( array_unique( $paths ) as $path ) {
			foreach ( $this->candidates( $path ) as $candidate ) {
				$candidates[ $candidate ][] = $path;
			}
		}
		if ( ! $candidates ) {
			return array();
		}
		$names = array_map( 'strval', array_keys( $candidates ) );
		$marks = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$sql   = "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN ({$marks})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, $names ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$this->check_error();

		$result = array();
		foreach ( (array) $rows as $row ) {
			foreach ( $candidates[ $row->meta_value ] ?? array() as $path ) {
				$result[ $path ][] = (int) $row->post_id;
			}
		}
		return array_map( static fn( array $ids ): array => array_values( array_unique( $ids ) ), $result );
	}

	/**
	 * The stored paths a found path may stand for.
	 *
	 * @param string $path Path under uploads.
	 * @return string[]
	 */
	private function candidates( string $path ): array {
		$list = array( $path );
		$stem = $path;
		$ext  = '';
		if ( preg_match( '/^(.+)(\.[^.\/]+)$/', $path, $m ) ) {
			$stem = $m[1];
			$ext  = $m[2];
		}
		if ( preg_match( '/^(.+)-\d+x\d+$/', $stem, $m ) ) {
			$stem   = $m[1];
			$list[] = $stem . $ext;
			$list[] = $stem . '-scaled' . $ext;
		}
		// A PDF's previews are named after it (doc-pdf.jpg, doc-pdf-150x150.jpg), with or without a size.
		if ( str_ends_with( $stem, '-pdf' ) ) {
			$list[] = substr( $stem, 0, -4 ) . '.pdf';
		}
		return $list;
	}

	/**
	 * Original plus every size, in bytes.
	 *
	 * @param int    $id   Media ID.
	 * @param string $file Path under uploads.
	 */
	private function total_size( int $id, string $file ): int {
		$meta = wp_get_attachment_metadata( $id );
		$meta = is_array( $meta ) ? $meta : array();
		$dir  = '' === $file ? '' : $this->base_dir . '/' . ltrim( dirname( $file ), '.' );
		$dir  = rtrim( $dir, '/' );

		$total = $this->bytes( $meta, $this->base_dir . '/' . $file );
		if ( ! empty( $meta['original_image'] ) ) {
			$total += $this->bytes( array(), $dir . '/' . $meta['original_image'] );
		}
		foreach ( $meta['sizes'] ?? array() as $size ) {
			$total += $this->bytes( $size, $dir . '/' . $size['file'] );
		}
		return $total;
	}

	/**
	 * Bytes from metadata's filesize, else from disk, else 0.
	 *
	 * @param array<string, mixed> $info Metadata holding an optional filesize.
	 * @param string               $path File path.
	 */
	private function bytes( array $info, string $path ): int {
		if ( isset( $info['filesize'] ) ) {
			return (int) $info['filesize'];
		}
		return is_file( $path ) ? (int) filesize( $path ) : 0;
	}

	/**
	 * Path stems (no extension) of the original and every size, e.g. 2024/05/photo for photo-scaled.jpg.
	 *
	 * @param int $id Media ID.
	 * @return string[]
	 */
	public function stems( int $id ): array {
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( '' === $file ) {
			return array();
		}
		$dir   = dirname( $file );
		$dir   = '.' === $dir ? '' : $dir . '/';
		$names = array( pathinfo( $file, PATHINFO_FILENAME ) );
		$meta  = wp_get_attachment_metadata( $id );
		foreach ( is_array( $meta ) && is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array() as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$names[] = pathinfo( (string) $size['file'], PATHINFO_FILENAME );
			}
		}
		$stems = array();
		foreach ( $names as $name ) {
			$stems[] = $dir . $name;
			$stems[] = $dir . (string) preg_replace( '/-(scaled|rotated)$/', '', $name );
		}
		return array_values( array_unique( $stems ) );
	}

	/**
	 * SQL conditions on a column that match every value that could mention these files by ID, class or path.
	 *
	 * @param int[]  $ids    Media IDs.
	 * @param string $column Trusted column name, e.g. meta_value.
	 * @return string[]
	 */
	public function like_conditions( array $ids, string $column ): array {
		global $wpdb;
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = $wpdb->prepare( "$column = %s", (string) $id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( array( ":$id;", ":\"$id\"", "\":$id", "\": $id", "\":\"$id\"", ",$id", "wp-image-$id" ) as $text ) {
				$out[] = $this->like( $column, '%' . $wpdb->esc_like( $text ) . '%' );
			}
			$out[] = $this->like( $column, $wpdb->esc_like( "$id," ) . '%' );
			foreach ( $this->stems( $id ) as $stem ) {
				foreach ( array( $stem, str_replace( '/', '\\/', $stem ) ) as $form ) {
					$out[] = $this->like( $column, '%' . $wpdb->esc_like( $form ) . '%' );
				}
			}
		}
		return $out;
	}

	/**
	 * One prepared LIKE condition.
	 *
	 * @param string $column  Trusted column name.
	 * @param string $pattern Escaped pattern.
	 */
	private function like( string $column, string $pattern ): string {
		global $wpdb;
		return $wpdb->prepare( "$column LIKE %s", $pattern ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Throw the database's error, so the job runner can report the cause.
	 *
	 * @throws RuntimeException When the last query failed.
	 */
	private function check_error(): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}
}
