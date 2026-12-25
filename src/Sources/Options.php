<?php
/**
 * Scan phase: media used in options, widgets, theme mods, the site icon and the logo (SPEC §9 component 5, F2, F3).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Sources;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Scan\Planner;
use RuntimeException;

/**
 * Reads this site's options in batches of at most 200, with the same value rules as post meta.
 * Unknown means keep: a number in a setting counts as a use when it is a media ID, unless
 * the option is a core setting whose default is a plain number.
 *
 * @phpstan-type Place array{type:string,label:string,found:array{ids:int[],paths:string[]}}
 */
final class Options {

	private const BATCH = 200;

	/** Core options whose default is a plain number that is never a media ID (from populate_options(), WP 7.0). */
	private const SKIP = array(
		'users_can_register',
		'use_balanceTags',
		'use_smilies',
		'require_name_email',
		'comments_notify',
		'posts_per_rss',
		'rss_use_excerpt',
		'mailserver_port',
		'default_category',
		'default_pingback_flag',
		'posts_per_page',
		'comment_moderation',
		'moderation_notify',
		'hack_file',
		'comment_max_links',
		'default_email_category',
		'comment_registration',
		'use_trackback',
		'uploads_use_yearmonth_folders',
		'default_link_category',
		'thumbnail_size_w',
		'thumbnail_size_h',
		'thumbnail_crop',
		'medium_size_w',
		'medium_size_h',
		'large_size_w',
		'large_size_h',
		'close_comments_for_old_posts',
		'close_comments_days_old',
		'thread_comments',
		'thread_comments_depth',
		'page_comments',
		'comments_per_page',
		'default_post_format',
		'link_manager_enabled',
		'finished_splitting_shared_terms',
		'medium_large_size_w',
		'medium_large_size_h',
		'show_comments_cookies_opt_in',
		'comment_previously_approved',
		'wp_attachment_pages_enabled',
		'wp_notes_notify',
	);

	/**
	 * Reads values like post meta does.
	 *
	 * @var Meta
	 */
	private Meta $meta;

	/**
	 * The media index.
	 *
	 * @var Index
	 */
	private Index $index;

	/**
	 * The sidebars and their widget IDs, read once per batch.
	 *
	 * @var array<mixed>|null
	 */
	private ?array $sidebars = null;

	/**
	 * Keep the index and build the value reader.
	 *
	 * @param Index $index Index.
	 * @param Store $store Store (unused: refs are returned and the Planner stores them).
	 */
	public function __construct( Index $index, Store $store ) {
		$this->index = $index;
		$this->meta  = new Meta( $index, $store );
	}

	/**
	 * Number of options to read.
	 */
	public function total(): int {
		global $wpdb;
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE " . $this->filter() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		$this->check_error();
		return (int) $count;
	}

	/**
	 * One batch of options after the cursor.
	 *
	 * @param int                 $after    Last option_id handled.
	 * @param float               $deadline microtime() after which the batch stops.
	 * @param array<string,mixed> $scan     Scan data.
	 * @return array<string,mixed>
	 */
	public function batch( int $after, float $deadline, array $scan ): array {
		unset( $scan );
		global $wpdb;
		$this->sidebars = null;
		$rows           = $this->rows( $wpdb->prepare( 'option_id > %d', $after ) . ' AND ' . $this->filter() . ' ORDER BY option_id ASC LIMIT ' . self::BATCH ); // phpcs:ignore WordPress.DB.PreparedSQL

		$places     = array();
		$unreadable = array();
		$next       = $after;
		$done       = 0;
		foreach ( $rows as $row ) {
			$next = (int) $row->option_id;
			++$done;
			$this->read_row( $row, $places, $unreadable );
			if ( $deadline < microtime( true ) ) {
				break;
			}
		}

		return array(
			'next'       => $next,
			'done'       => $done,
			'finished'   => count( $rows ) === $done && self::BATCH > count( $rows ),
			'refs'       => $this->refs( $places ),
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
		$media_ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $media_ids ) ) ) ), 0, 20 );
		if ( ! $media_ids ) {
			return array(
				'refs'       => array(),
				'unreadable' => array(),
			);
		}
		$this->sidebars = null;
		$rows           = $this->rows( $this->filter() . ' AND (' . implode( ' OR ', $this->needles( $media_ids ) ) . ') ORDER BY option_id ASC' );
		$places         = array();
		$bad            = array();
		foreach ( $rows as $row ) {
			$this->read_row( $row, $places, $bad );
		}
		$wanted = array_flip( $media_ids );
		$refs   = array_filter( $this->refs( $places ), static fn( array $ref ): bool => isset( $wanted[ $ref['media_id'] ] ) );
		return array(
			'refs'       => array_values( $refs ),
			'unreadable' => $bad,
		);
	}

	/**
	 * Option rows for a WHERE/ORDER clause; values over the read limit are not loaded.
	 *
	 * @param string $clause Prepared SQL after WHERE.
	 * @return object[]
	 *
	 * @phpstan-return list<object{option_id:string,option_name:string,value_length:string,option_value:string}>
	 */
	private function rows( string $clause ): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT option_id, option_name, LENGTH(option_value) AS value_length, IF(LENGTH(option_value) > %d, '', option_value) AS option_value FROM {$wpdb->options} WHERE ", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Planner::READ_LIMIT
			) . $clause // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
		$this->check_error();
		return array_values( (array) $rows );
	}

	/**
	 * SQL for the options that are read: not caches, not ours, not plain-number core settings.
	 */
	private function filter(): string {
		global $wpdb;
		$like = array( '_transient_', '_site_transient_', 'perfum_' );
		$sql  = array();
		foreach ( $like as $prefix ) {
			$sql[] = $wpdb->prepare( 'option_name NOT LIKE %s', $wpdb->esc_like( $prefix ) . '%' );
		}
		$marks = implode( ',', array_fill( 0, count( self::SKIP ), '%s' ) );
		$sql[] = $wpdb->prepare( "option_name NOT IN ($marks)", self::SKIP ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return implode( ' AND ', $sql );
	}

	/**
	 * SQL conditions that match every row batch() could read a use of these files from.
	 *
	 * @param int[] $ids Media IDs.
	 * @return string[]
	 */
	private function needles( array $ids ): array {
		global $wpdb;
		$conditions = array();
		foreach ( $ids as $id ) {
			$conditions[] = $wpdb->prepare( 'option_value = %s', (string) $id );
			$likes        = array( "%:$id;%", "%:\"$id\"%", "%\":$id%", "%\": $id%", "%\":\"$id\"%", "%,$id%", "$id,%" );
			foreach ( $likes as $like ) {
				$conditions[] = $wpdb->prepare( 'option_value LIKE %s', $this->escape_like( $like ) );
			}
			$conditions[] = $wpdb->prepare( 'option_value LIKE %s', '%' . $wpdb->esc_like( "wp-image-$id" ) . '%' );
			foreach ( $this->stems( $id ) as $stem ) {
				foreach ( array( $stem, str_replace( '/', '\\/', $stem ) ) as $form ) {
					$conditions[] = $wpdb->prepare( 'option_value LIKE %s', '%' . $wpdb->esc_like( $form ) . '%' );
				}
			}
		}
		return $conditions;
	}

	/**
	 * Escape the text between the % wildcards of a LIKE pattern.
	 *
	 * @param string $pattern Pattern with % at the ends.
	 */
	private function escape_like( string $pattern ): string {
		global $wpdb;
		return ( str_starts_with( $pattern, '%' ) ? '%' : '' ) . $wpdb->esc_like( trim( $pattern, '%' ) ) . ( str_ends_with( $pattern, '%' ) ? '%' : '' );
	}

	/**
	 * Path stems (no extension) of the original and every size, e.g. 2024/05/photo for photo-scaled.jpg.
	 *
	 * @param int $id Media ID.
	 * @return string[]
	 */
	private function stems( int $id ): array {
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
	 * Read one option row into places, or note that it cannot be read.
	 *
	 * @param object             $row        Option row.
	 * @param array<int,mixed[]> $places     Found uses.
	 * @param string[]           $unreadable Notes.
	 *
	 * @phpstan-param object{option_id:string,option_name:string,value_length:string,option_value:string} $row
	 */
	private function read_row( object $row, array &$places, array &$unreadable ): void {
		$name = (string) $row->option_name;
		if ( (int) $row->value_length > Planner::READ_LIMIT ) {
			/* translators: %s: option name */
			$unreadable[] = sprintf( __( 'Setting %s is over 2 MB', 'performant-unused-media' ), $name );
			return;
		}
		$value = (string) $row->option_value;
		$parts = $this->split( $name, $value );
		if ( null === $parts ) {
			/* translators: %s: option name */
			$unreadable[] = sprintf( __( 'Setting %s could not be read', 'performant-unused-media' ), $name );
			return;
		}
		foreach ( $parts as $part ) {
			$found = array(
				'ids'   => array(),
				'paths' => array(),
			);
			if ( ! $this->meta->read_value( $part['value'], $found ) ) {
				/* translators: %s: option name */
				$unreadable[] = sprintf( __( 'Setting %s could not be read', 'performant-unused-media' ), $name );
				continue;
			}
			$places[] = array(
				'type'  => $part['type'],
				'label' => $part['label'],
				'found' => $found,
			);
		}
	}

	/**
	 * Split an option into the places it holds: widget instances, theme mods, or the option itself.
	 *
	 * @param string $name  Option name.
	 * @param string $value Raw value.
	 * @return array<int,array{type:string,label:string,value:string}>|null Null when it cannot be decoded.
	 */
	private function split( string $name, string $value ): ?array {
		$is_widget = str_starts_with( $name, 'widget_' );
		$is_mods   = str_starts_with( $name, 'theme_mods_' );
		if ( ( ! $is_widget && ! $is_mods ) || ! is_serialized( $value ) ) {
			return array( $this->single( $name, $value ) );
		}
		$data = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $data && 'b:0;' !== trim( $value ) ) {
			return null;
		}
		if ( ! is_array( $data ) ) {
			return array( $this->single( $name, $value ) );
		}
		$parts = array();
		foreach ( $data as $key => $item ) {
			if ( $is_widget && ! is_array( $item ) ) {
				continue;
			}
			$parts[] = array(
				'type'  => $is_widget ? 'widget' : ( 'custom_logo' === $key ? 'custom_logo' : 'theme_mod' ),
				'label' => $is_widget ? $this->widget_label( substr( $name, 7 ), (int) $key, $item ) : $this->mod_label( substr( $name, 11 ), (string) $key ),
				'value' => serialize( $item ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			);
		}
		return $parts;
	}

	/**
	 * A plain option: the site icon, or any other setting.
	 *
	 * @param string $name  Option name.
	 * @param string $value Raw value.
	 * @return array{type:string,label:string,value:string}
	 */
	private function single( string $name, string $value ): array {
		if ( 'site_icon' === $name ) {
			return array(
				'type'  => 'site_icon',
				'label' => __( 'Site icon', 'performant-unused-media' ),
				'value' => $value,
			);
		}
		return array(
			'type'  => 'option',
			/* translators: %s: option name */
			'label' => sprintf( __( 'Setting %s', 'performant-unused-media' ), $name ),
			'value' => $value,
		);
	}

	/**
	 * Label of a theme mod.
	 *
	 * @param string $theme Stylesheet.
	 * @param string $key   Mod name.
	 */
	private function mod_label( string $theme, string $key ): string {
		if ( 'custom_logo' === $key ) {
			/* translators: %s: theme stylesheet */
			return sprintf( __( 'Site logo (theme %s)', 'performant-unused-media' ), $theme );
		}
		/* translators: 1: Customizer setting, 2: theme stylesheet */
		return sprintf( __( 'Customizer setting %1$s (theme %2$s)', 'performant-unused-media' ), $key, $theme );
	}

	/**
	 * Label of a widget instance, with "(inactive)" when no sidebar shows it.
	 *
	 * @param string       $type     Widget type (option name without `widget_`).
	 * @param int          $number   Instance number.
	 * @param array<mixed> $instance Instance settings.
	 */
	private function widget_label( string $type, int $number, array $instance ): string {
		$title = isset( $instance['title'] ) && is_string( $instance['title'] ) && '' !== $instance['title'] ? $instance['title'] : $type;
		/* translators: %s: widget title */
		$label = sprintf( __( 'Widget “%s”', 'performant-unused-media' ), $title );
		if ( ! $this->in_sidebar( $type . '-' . $number ) ) {
			$label .= ' ' . __( '(inactive)', 'performant-unused-media' );
		}
		return $label;
	}

	/**
	 * Is the widget in an active sidebar?
	 *
	 * @param string $widget_id Instance ID.
	 */
	private function in_sidebar( string $widget_id ): bool {
		if ( null === $this->sidebars ) {
			$value          = get_option( 'sidebars_widgets', array() );
			$this->sidebars = is_array( $value ) ? $value : array();
		}
		foreach ( $this->sidebars as $name => $ids ) {
			if ( 'wp_inactive_widgets' !== $name && is_array( $ids ) && in_array( $widget_id, $ids, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Turn found IDs and paths into refs, one per media and place.
	 *
	 * @param array<int,mixed[]> $places Found uses.
	 * @return array<int,array<string,mixed>>
	 */
	private function refs( array $places ): array {
		$all_ids   = array();
		$all_paths = array();
		foreach ( $places as $place ) {
			$all_ids   = array_merge( $all_ids, $place['found']['ids'] );
			$all_paths = array_merge( $all_paths, $place['found']['paths'] );
		}
		$media = $all_ids ? array_flip( $this->index->attachments_among( $all_ids ) ) : array();
		$by    = $all_paths ? $this->index->ids_for_paths( array_values( array_unique( $all_paths ) ) ) : array();

		$refs = array();
		foreach ( $places as $place ) {
			$hits = array_filter( $place['found']['ids'], static fn( int $id ): bool => isset( $media[ $id ] ) );
			foreach ( $place['found']['paths'] as $path ) {
				$hits = array_merge( $hits, $by[ $path ] ?? array() );
			}
			foreach ( array_unique( $hits ) as $media_id ) {
				$refs[ $media_id . '|' . $place['type'] . '|' . $place['label'] ] = array(
					'media_id'  => (int) $media_id,
					'type'      => $place['type'],
					'source_id' => 0,
					'label'     => $place['label'],
				);
			}
		}
		return array_values( $refs );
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
