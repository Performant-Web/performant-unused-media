<?php
/**
 * Scan phase: media used in post content (SPEC §9 component 3, F2, F3).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Sources;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Scan\Planner;
use RuntimeException;

/**
 * Reads every post of every type but attachments, in every status, in batches of at most 100.
 * Unknown means keep: any block `id` that is a media ID counts as a use.
 *
 * @phpstan-type Row object{ID:string,post_title:string,post_type:string,post_status:string,post_parent:string,content_length:string,post_content:string}
 */
final class Content {

	private const BATCH = 100;

	/**
	 * The media index.
	 *
	 * @var Index
	 */
	private Index $index;

	/**
	 * Uploads base path and host, for the URL pattern.
	 *
	 * @var array{host:string,path:string}
	 */
	private array $uploads;

	/**
	 * Keep the index.
	 *
	 * @param Index $index Index.
	 * @param Store $store Store (unused: refs are returned and the Planner stores them).
	 */
	public function __construct( Index $index, Store $store ) {
		unset( $store );
		$this->index   = $index;
		$parts         = wp_parse_url( (string) wp_get_upload_dir()['baseurl'] );
		$port          = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$this->uploads = array(
			'host' => ( $parts['host'] ?? '' ) . $port,
			'path' => untrailingslashit( $parts['path'] ?? '' ),
		);
	}

	/**
	 * Number of posts to read.
	 */
	public function total(): int {
		global $wpdb;
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type <> 'attachment'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->check_error();
		return (int) $count;
	}

	/**
	 * One batch of posts after the cursor.
	 *
	 * @param int                 $after    Last post ID handled.
	 * @param float               $deadline microtime() after which the batch stops.
	 * @param array<string,mixed> $scan     Scan data.
	 * @return array<string,mixed>
	 */
	public function batch( int $after, float $deadline, array $scan ): array {
		unset( $scan );
		$posts = $this->posts( $after );
		$this->prime_parents( $posts );

		$found      = array();
		$unreadable = array();
		$next       = $after;
		$done       = 0;
		foreach ( $posts as $post ) {
			$next = (int) $post->ID;
			++$done;
			if ( (int) $post->content_length > Planner::READ_LIMIT ) {
				$unreadable[] = $this->unreadable_label( $post );
			} else {
				$found[ $next ] = $this->scan_content( (string) $post->post_content );
			}
			if ( $deadline < microtime( true ) ) {
				break;
			}
		}

		$refs = $this->refs( array_slice( $posts, 0, $done ), $found );
		return array(
			'next'       => $next,
			'done'       => $done,
			'finished'   => count( $posts ) === $done && self::BATCH > count( $posts ),
			'refs'       => $refs,
			'unreadable' => $unreadable,
		);
	}

	/**
	 * The refs of this source that point at the given media (at most 20), read with the same code as batch().
	 *
	 * @param int[] $media_ids Media IDs.
	 * @return array{refs: list<array<string,mixed>>, unreadable: string[]}
	 */
	public function recheck( array $media_ids ): array {
		global $wpdb;
		$media_ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $media_ids ) ) ) ), 0, 20 );
		$none      = array(
			'refs'       => array(),
			'unreadable' => array(),
		);
		if ( ! $media_ids ) {
			return $none;
		}
		$conditions = $this->index->like_conditions( $media_ids, 'post_content' );
		foreach ( $media_ids as $id ) {
			foreach ( array( "\"id\":$id", "\"mediaId\":$id" ) as $text ) {
				$conditions[] = $wpdb->prepare( 'post_content LIKE %s', '%' . $wpdb->esc_like( $text ) . '%' );
			}
		}
		foreach ( array( '[gallery', '[playlist', '"ids":' ) as $text ) {
			$conditions[] = $wpdb->prepare( 'post_content LIKE %s', '%' . $wpdb->esc_like( $text ) . '%' );
		}
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT ID, post_title, post_type, post_status, post_parent, LENGTH(post_content) AS content_length,
				IF(LENGTH(post_content) > %d, '', post_content) AS post_content
				FROM {$wpdb->posts} WHERE post_type <> 'attachment' AND ID > 0 AND (", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Planner::READ_LIMIT
			) . implode( ' OR ', $conditions ) . ') ORDER BY ID ASC' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
		$this->check_error();
		$posts = (array) $rows;
		$this->prime_parents( $posts );
		$found      = array();
		$unreadable = array();
		foreach ( $posts as $post ) {
			if ( (int) $post->content_length > Planner::READ_LIMIT ) {
				$unreadable[] = $this->unreadable_label( $post );
			} else {
				$found[ (int) $post->ID ] = $this->scan_content( (string) $post->post_content );
			}
		}
		$wanted = array_flip( $media_ids );
		$refs   = array_filter( $this->refs( $posts, $found ), static fn( array $ref ): bool => isset( $wanted[ $ref['media_id'] ] ) );
		return array(
			'refs'       => array_values( $refs ),
			'unreadable' => $unreadable,
		);
	}

	/**
	 * Post rows; content over the read limit is not loaded.
	 *
	 * @param int $after Continue after this ID.
	 * @return Row[]
	 */
	private function posts( int $after ): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID, post_title, post_type, post_status, post_parent, LENGTH(post_content) AS content_length,
				IF(LENGTH(post_content) > %d, '', post_content) AS post_content
				FROM {$wpdb->posts} WHERE post_type <> 'attachment' AND ID > %d ORDER BY ID ASC LIMIT %d",
				Planner::READ_LIMIT,
				$after,
				self::BATCH
			)
		);
		$this->check_error();
		return (array) $rows;
	}

	/**
	 * Load the titles of revision parents in one query.
	 *
	 * @param Row[] $posts Post rows.
	 */
	private function prime_parents( array $posts ): void {
		$parents = array();
		foreach ( $posts as $post ) {
			if ( 'revision' === $post->post_type && $post->post_parent ) {
				$parents[] = (int) $post->post_parent;
			}
		}
		if ( $parents ) {
			_prime_post_caches( array_values( array_unique( $parents ) ), false, false );
		}
	}

	/**
	 * Everything one post's content points at.
	 *
	 * @param string $content Post content.
	 * @return array{ids:int[],paths:string[]}
	 */
	private function scan_content( string $content ): array {
		$ids = array_merge( $this->block_ids( $content ), $this->class_ids( $content ), $this->shortcode_ids( $content ) );
		return array(
			'ids'   => $ids,
			'paths' => $this->paths( $content ),
		);
	}

	/**
	 * Turn found IDs and paths into refs, one per media and post.
	 *
	 * @param object[]                                   $posts Posts read.
	 * @param array<int,array{ids:int[],paths:string[]}> $found Per post ID.
	 * @return array<int,array<string,mixed>>
	 *
	 * @phpstan-param Row[] $posts
	 */
	private function refs( array $posts, array $found ): array {
		$all_ids   = array();
		$all_paths = array();
		foreach ( $found as $item ) {
			$all_ids   = array_merge( $all_ids, $item['ids'] );
			$all_paths = array_merge( $all_paths, $item['paths'] );
		}
		$media = array_flip( $this->index->attachments_among( $all_ids ) );
		$by    = $all_paths ? $this->index->ids_for_paths( array_values( array_unique( $all_paths ) ) ) : array();

		$refs = array();
		foreach ( $posts as $post ) {
			$item = $found[ (int) $post->ID ] ?? null;
			if ( ! $item ) {
				continue;
			}
			$hits = array_filter( $item['ids'], static fn( int $id ): bool => isset( $media[ $id ] ) );
			foreach ( $item['paths'] as $path ) {
				$hits = array_merge( $hits, $by[ $path ] ?? array() );
			}
			foreach ( array_unique( $hits ) as $media_id ) {
				$refs[] = array(
					'media_id'  => (int) $media_id,
					'type'      => 'content',
					'source_id' => 'revision' === $post->post_type ? (int) $post->post_parent : (int) $post->ID,
					'label'     => $this->label( $post ),
				);
			}
		}
		return $refs;
	}

	/**
	 * Integer `id` and `mediaId`, and `ids` lists, in every block.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	private function block_ids( string $content ): array {
		if ( ! str_contains( $content, '<!-- wp:' ) ) {
			return array();
		}
		return $this->walk( parse_blocks( $content ) );
	}

	/**
	 * Collect IDs from blocks and their inner blocks.
	 *
	 * @param array<int|string,array<string,mixed>> $blocks Parsed blocks.
	 * @return int[]
	 */
	private function walk( array $blocks ): array {
		$ids = array();
		foreach ( $blocks as $block ) {
			$attrs = (array) ( $block['attrs'] ?? array() );
			foreach ( array( 'id', 'mediaId' ) as $key ) {
				if ( isset( $attrs[ $key ] ) && is_int( $attrs[ $key ] ) ) {
					$ids[] = $attrs[ $key ];
				}
			}
			if ( isset( $attrs['ids'] ) && is_array( $attrs['ids'] ) ) {
				$ids = array_merge( $ids, array_filter( $attrs['ids'], 'is_int' ) );
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$ids = array_merge( $ids, $this->walk( $block['innerBlocks'] ) );
			}
		}
		return $ids;
	}

	/**
	 * IDs from `wp-image-N` classes.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public function class_ids( string $content ): array {
		preg_match_all( '/wp-image-(\d+)/', $content, $m );
		return array_map( 'intval', $m[1] );
	}

	/**
	 * IDs from `ids` and `include` of [gallery] and [playlist].
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	private function shortcode_ids( string $content ): array {
		if ( ! str_contains( $content, '[gallery' ) && ! str_contains( $content, '[playlist' ) ) {
			return array();
		}
		$ids = array();
		preg_match_all( '/' . get_shortcode_regex( array( 'gallery', 'playlist' ) ) . '/', $content, $m, PREG_SET_ORDER );
		foreach ( $m as $match ) {
			$atts = shortcode_parse_atts( $match[3] );
			foreach ( array( 'ids', 'include' ) as $key ) {
				if ( isset( $atts[ $key ] ) ) {
					$ids = array_merge( $ids, array_map( 'intval', explode( ',', (string) $atts[ $key ] ) ) );
				}
			}
		}
		return $ids;
	}

	/**
	 * Paths under uploads of every uploads URL in the content.
	 *
	 * @param string $content Post content.
	 * @return string[]
	 */
	public function paths( string $content ): array {
		$content = str_replace( '\\/', '/', $content );
		if ( '' === $this->uploads['path'] || ! str_contains( $content, $this->uploads['path'] . '/' ) ) {
			return array();
		}
		$pattern = '#(?:(?:https?:)?//' . preg_quote( $this->uploads['host'], '#' ) . ')?'
			. preg_quote( $this->uploads['path'], '#' ) . '/[^"\'\s)<>,?]+#i';
		preg_match_all( $pattern, $content, $m );
		$paths = array();
		foreach ( $m[0] as $url ) {
			$path = $this->index->relative_path( $url );
			if ( null !== $path ) {
				$paths[] = $path;
			}
		}
		return $paths;
	}

	/**
	 * The ref label: the title, and the state when it is not published.
	 *
	 * @param object $post Post row.
	 *
	 * @phpstan-param Row $post
	 */
	private function label( object $post ): string {
		return implode( '', self::title_and_state( $post ) );
	}

	/**
	 * The title to show and the state suffix (draft, in trash, revision...), shared with Sources\Meta.
	 *
	 * @param object $post Post row.
	 * @return array{0:string,1:string}
	 *
	 * @phpstan-param object{post_title:string,post_type:string,post_status:string,post_parent:string} $post
	 */
	public static function title_and_state( object $post ): array {
		$title = $post->post_title;
		if ( 'revision' === $post->post_type ) {
			$parent = $post->post_parent ? get_post( (int) $post->post_parent ) : null;
			$title  = $parent ? $parent->post_title : $title;
			$suffix = __( ' (revision)', 'performant-unused-media' );
		} else {
			$suffixes = array(
				'draft'   => __( ' (draft)', 'performant-unused-media' ),
				'pending' => __( ' (pending)', 'performant-unused-media' ),
				'private' => __( ' (private)', 'performant-unused-media' ),
				'future'  => __( ' (scheduled)', 'performant-unused-media' ),
				'trash'   => __( ' (in trash)', 'performant-unused-media' ),
			);
			$suffix   = $suffixes[ $post->post_status ] ?? '';
		}
		return array( '' === trim( (string) $title ) ? __( '(no title)', 'performant-unused-media' ) : (string) $title, $suffix );
	}

	/**
	 * Plain-words note for a post that is too large to read (F3).
	 *
	 * @param object $post Post row.
	 *
	 * @phpstan-param Row $post
	 */
	private function unreadable_label( object $post ): string {
		$title = '' === trim( (string) $post->post_title ) ? __( '(no title)', 'performant-unused-media' ) : $post->post_title;
		/* translators: 1: post title, 2: post ID */
		return sprintf( __( 'Content of “%1$s” (ID %2$d) is over 2 MB', 'performant-unused-media' ), $title, (int) $post->ID );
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
