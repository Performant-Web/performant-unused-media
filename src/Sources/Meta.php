<?php
/**
 * Scan phase: media used in post meta (SPEC §9 component 4, F2, F3).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Sources;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Scan\Planner;
use RuntimeException;

/**
 * Reads the meta of every post (attachments too), in batches of at most 100 posts.
 * Unknown means keep: a number under an `*_id` key counts as a use when it is a media ID.
 *
 * @phpstan-type Post object{ID:string,post_title:string,post_type:string,post_status:string,post_parent:string}
 * @phpstan-type MetaRow object{post_id:string,meta_key:string,value_length:string,meta_value:string}
 * @phpstan-type Found array{ids:int[],paths:string[]}
 */
final class Meta {

	private const BATCH = 100;

	private const SKIP_ATTACHMENT = array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_wp_attachment_image_alt' );

	private const SKIP_ALL = array( '_perfum_held', '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug' );

	private const ID_KEYS = array( 'id', 'ID', 'image_id', 'attachment_id', 'thumbnail_id', 'media_id' );

	private const LIST_KEYS = array( 'ids', 'gallery' );

	/**
	 * The media index.
	 *
	 * @var Index
	 */
	private Index $index;

	/**
	 * Reads text for uploads URLs and wp-image classes, exactly as the content phase does.
	 *
	 * @var Content
	 */
	private Content $text;

	/**
	 * Keep the index.
	 *
	 * @param Index $index Index.
	 * @param Store $store Store (unused: refs are returned and the Planner stores them).
	 */
	public function __construct( Index $index, Store $store ) {
		$this->index = $index;
		$this->text  = new Content( $index, $store );
	}

	/**
	 * Number of posts to read.
	 */
	public function total(): int {
		global $wpdb;
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
		$meta  = $posts ? $this->meta( array_map( static fn( $p ) => (int) $p->ID, $posts ) ) : array();
		$this->prime_parents( $posts );

		$items      = array();
		$unreadable = array();
		$next       = $after;
		$done       = 0;
		foreach ( $posts as $post ) {
			$next = (int) $post->ID;
			++$done;
			foreach ( $meta[ $next ] ?? array() as $row ) {
				$this->read_row( $post, $row, $items, $unreadable );
			}
			if ( $deadline < microtime( true ) ) {
				break;
			}
		}

		return array(
			'next'       => $next,
			'done'       => $done,
			'finished'   => count( $posts ) === $done && self::BATCH > count( $posts ),
			'refs'       => $this->refs( $items ),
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
		if ( ! $media_ids ) {
			return array(
				'refs'       => array(),
				'unreadable' => array(),
			);
		}
		$conditions = $this->index->like_conditions( $media_ids, 'm.meta_value' );
		$rows       = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_type, p.post_status, p.post_parent, m.meta_key, LENGTH(m.meta_value) AS value_length,
				IF(LENGTH(m.meta_value) > %d, '', m.meta_value) AS meta_value
				FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE (", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Planner::READ_LIMIT
			) . implode( ' OR ', $conditions ) . ') ORDER BY m.meta_id ASC' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
		$this->check_error();
		$rows = (array) $rows;
		$this->prime_parents( $rows );
		$items      = array();
		$unreadable = array();
		foreach ( $rows as $row ) {
			$this->read_row( $row, $row, $items, $unreadable );
		}
		$wanted = array_flip( $media_ids );
		$refs   = array_filter( $this->refs( $items ), static fn( array $ref ): bool => isset( $wanted[ $ref['media_id'] ] ) );
		return array(
			'refs'       => array_values( $refs ),
			'unreadable' => $unreadable,
		);
	}

	/**
	 * Post rows.
	 *
	 * @param int $after Continue after this ID.
	 * @return object[]
	 *
	 * @phpstan-return Post[]
	 */
	private function posts( int $after ): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID, post_title, post_type, post_status, post_parent FROM {$wpdb->posts} WHERE ID > %d ORDER BY ID ASC LIMIT %d",
				$after,
				self::BATCH
			)
		);
		$this->check_error();
		return (array) $rows;
	}

	/**
	 * Meta rows of the posts, grouped by post; values over the read limit are not loaded.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int,object[]>
	 *
	 * @phpstan-return array<int,MetaRow[]>
	 */
	private function meta( array $ids ): array {
		global $wpdb;
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT post_id, meta_key, LENGTH(meta_value) AS value_length, IF(LENGTH(meta_value) > %d, '', meta_value) AS meta_value
				FROM {$wpdb->postmeta} WHERE post_id IN ($marks) ORDER BY meta_id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_merge( array( Planner::READ_LIMIT ), $ids )
			)
		);
		$this->check_error();
		$by = array();
		foreach ( (array) $rows as $row ) {
			$by[ (int) $row->post_id ][] = $row;
		}
		return $by;
	}

	/**
	 * Load the titles of revision parents in one query.
	 *
	 * @param object[] $posts Post rows.
	 *
	 * @phpstan-param Post[] $posts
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
	 * Read one meta row into $items, or note that it cannot be read.
	 *
	 * @param object             $post       Post row.
	 * @param object             $row        Meta row.
	 * @param array<int,mixed[]> $items      Found uses.
	 * @param string[]           $unreadable Notes.
	 *
	 * @phpstan-param Post $post
	 * @phpstan-param MetaRow $row
	 */
	private function read_row( object $post, object $row, array &$items, array &$unreadable ): void {
		$key = (string) $row->meta_key;
		if ( in_array( $key, self::SKIP_ALL, true ) || ( 'attachment' === $post->post_type && in_array( $key, self::SKIP_ATTACHMENT, true ) ) ) {
			return;
		}
		$found = array(
			'ids'   => array(),
			'paths' => array(),
		);
		if ( (int) $row->value_length > Planner::READ_LIMIT ) {
			/* translators: 1: custom field name, 2: post title, 3: post ID */
			$unreadable[] = sprintf( __( 'Custom field %1$s of “%2$s” (ID %3$d) is over 2 MB', 'performant-unused-media' ), $key, $post->post_title, (int) $post->ID );
			return;
		}
		if ( ! $this->read_value( (string) $row->meta_value, $found ) ) {
			/* translators: 1: custom field name, 2: post title, 3: post ID */
			$unreadable[] = sprintf( __( 'Custom field %1$s of “%2$s” (ID %3$d) could not be read', 'performant-unused-media' ), $key, $post->post_title, (int) $post->ID );
			return;
		}
		$items[] = array(
			'post'     => $post,
			'key'      => $key,
			'featured' => '_thumbnail_id' === $key,
			'ids'      => $found['ids'],
			'paths'    => $found['paths'],
		);
	}

	/**
	 * Collect candidate IDs and upload paths from one value.
	 *
	 * @param string $value Meta value.
	 * @param array  $found Filled in.
	 *
	 * @phpstan-param Found $found
	 * @return bool False when the value looks structured but cannot be decoded.
	 */
	public function read_value( string $value, array &$found ): bool {
		if ( is_serialized( $value ) ) {
			$data = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions
			if ( false === $data && 'b:0;' !== trim( $value ) ) {
				return false;
			}
			$this->walk( $data, $found );
			return true;
		}
		$trimmed = trim( $value );
		if ( str_starts_with( $trimmed, '{"' ) || str_starts_with( $trimmed, '[{' ) ) {
			$data = json_decode( $trimmed, true );
			if ( null === $data ) {
				return false;
			}
			$this->walk( $data, $found );
			return true;
		}
		$this->walk( $value, $found );
		return true;
	}

	/**
	 * Walk a decoded value with an explicit stack (no recursion).
	 *
	 * @param mixed $data  Value.
	 * @param array $found Filled in.
	 *
	 * @phpstan-param Found $found
	 */
	private function walk( $data, array &$found ): void {
		$stack = array( array( '', $data ) );
		while ( $stack ) {
			list( $key, $value ) = array_pop( $stack );
			if ( is_object( $value ) ) {
				$value = (array) $value;
			}
			if ( is_array( $value ) ) {
				$this->list_ids( (string) $key, $value, $found );
				foreach ( $value as $k => $v ) {
					$stack[] = array( $k, $v );
				}
				continue;
			}
			if ( is_int( $value ) || is_string( $value ) ) {
				$this->scalar( (string) $key, $value, $found );
			}
		}
	}

	/**
	 * A scalar: a whole number may be a media ID (top level, or under an ID key); a string is text.
	 *
	 * @param string     $key   Key it sits under ('' at top level).
	 * @param int|string $value Value.
	 * @param array      $found Filled in.
	 *
	 * @phpstan-param Found $found
	 */
	private function scalar( string $key, $value, array &$found ): void {
		$is_id_key = '' === $key || in_array( $key, self::ID_KEYS, true ) || str_ends_with( $key, '_id' );
		if ( $is_id_key && $this->whole( $value ) ) {
			$found['ids'][] = (int) $value;
		}
		if ( is_string( $value ) && ( in_array( $key, self::LIST_KEYS, true ) || str_ends_with( $key, '_ids' ) ) ) {
			foreach ( explode( ',', $value ) as $part ) {
				if ( $this->whole( $part ) ) {
					$found['ids'][] = (int) $part;
				}
			}
		}
		if ( is_string( $value ) && '' !== $value && ! $this->whole( $value ) ) {
			$found['ids']   = array_merge( $found['ids'], $this->text->class_ids( $value ) );
			$found['paths'] = array_merge( $found['paths'], $this->text->paths( $value ) );
		}
	}

	/**
	 * Lists of IDs under `ids`, `gallery` or `*_ids`: an array, or a comma-separated string.
	 *
	 * @param string $key   Key the array sits under.
	 * @param array  $value The array.
	 * @param array  $found Filled in.
	 *
	 * @phpstan-param array<mixed> $value
	 * @phpstan-param Found $found
	 */
	private function list_ids( string $key, array $value, array &$found ): void {
		if ( in_array( $key, self::LIST_KEYS, true ) || str_ends_with( $key, '_ids' ) ) {
			foreach ( $value as $v ) {
				if ( $this->whole( $v ) ) {
					$found['ids'][] = (int) $v;
				}
			}
		}
	}

	/**
	 * Is this a whole number above zero?
	 *
	 * @param mixed $value Value.
	 */
	private function whole( $value ): bool {
		return ( is_int( $value ) && $value > 0 ) || ( is_string( $value ) && ctype_digit( trim( $value ) ) && (int) $value > 0 );
	}

	/**
	 * Turn found IDs and paths into refs, one per media, post and key.
	 *
	 * @param array<int,mixed[]> $items Found uses.
	 * @return array<int,array<string,mixed>>
	 */
	private function refs( array $items ): array {
		$all_ids   = array();
		$all_paths = array();
		foreach ( $items as $item ) {
			$all_ids   = array_merge( $all_ids, $item['ids'] );
			$all_paths = array_merge( $all_paths, $item['paths'] );
		}
		$media = $all_ids ? array_flip( $this->index->attachments_among( $all_ids ) ) : array();
		$by    = $all_paths ? $this->index->ids_for_paths( array_values( array_unique( $all_paths ) ) ) : array();

		$refs = array();
		foreach ( $items as $item ) {
			$post = $item['post'];
			$hits = array_filter( $item['ids'], static fn( int $id ): bool => isset( $media[ $id ] ) );
			foreach ( $item['paths'] as $path ) {
				$hits = array_merge( $hits, $by[ $path ] ?? array() );
			}
			$source = 'revision' === $post->post_type ? (int) $post->post_parent : (int) $post->ID;
			foreach ( array_unique( $hits ) as $media_id ) {
				$refs[ $media_id . '|' . $post->ID . '|' . $item['key'] ] = array(
					'media_id'  => (int) $media_id,
					'type'      => $item['featured'] ? 'featured' : 'meta',
					'source_id' => $source,
					'label'     => $this->label( $post, $item ),
				);
			}
		}
		return array_values( $refs );
	}

	/**
	 * The ref label.
	 *
	 * @param object $post Post row.
	 * @param array  $item Found use.
	 *
	 * @phpstan-param Post $post
	 * @phpstan-param array<string,mixed> $item
	 */
	private function label( object $post, array $item ): string {
		list( $title, $suffix ) = Content::title_and_state( $post );
		if ( $item['featured'] ) {
			/* translators: %s: post title */
			return sprintf( __( 'Featured image of “%s”', 'performant-unused-media' ), $title ) . $suffix;
		}
		/* translators: 1: custom field name, 2: post title */
		return sprintf( __( 'Custom field %1$s of “%2$s”', 'performant-unused-media' ), $item['key'], $title ) . $suffix;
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
