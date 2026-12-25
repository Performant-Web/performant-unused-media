<?php
/**
 * Scan phase: media that other code declares as used, on the perfum_used_attachment_ids filter (SPEC §9 component 7, F2).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Sources;

use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use ReflectionFunction;
use ReflectionMethod;
use Throwable;

/**
 * One batch. Each callback on the filter is called alone so the IDs it returns can be named after
 * the plugin, theme or must-use plugin whose file defines it. A callback that fails makes the
 * scan say so (files not found used become "Can't tell"), and the scan goes on.
 */
final class Declared {

	public const FILTER = 'perfum_used_attachment_ids';

	/**
	 * The media index.
	 *
	 * @var Index
	 */
	private Index $index;

	/**
	 * Keep the index.
	 *
	 * @param Index $index Index.
	 * @param Store $store Store (unused: refs are returned and the Planner stores them).
	 */
	public function __construct( Index $index, Store $store ) {
		unset( $store );
		$this->index = $index;
	}

	/**
	 * One unit of work: the filter.
	 */
	public function total(): int {
		return 1;
	}

	/**
	 * Apply the filter and name who declared each ID.
	 *
	 * @param int                 $after    Unused.
	 * @param float               $deadline Unused.
	 * @param array<string,mixed> $scan     Unused.
	 * @return array<string,mixed>
	 */
	public function batch( int $after, float $deadline, array $scan ): array {
		unset( $after, $deadline, $scan );
		$found = $this->collect();
		return array(
			'next'       => 0,
			'done'       => 1,
			'finished'   => true,
			'refs'       => $this->refs( $found['by'] ),
			'unreadable' => $found['unreadable'],
		);
	}

	/**
	 * The refs for the asked files only.
	 *
	 * @param int[] $media_ids Media IDs.
	 * @return array{refs: list<array<string,mixed>>, unreadable: string[]}
	 */
	public function recheck( array $media_ids ): array {
		$wanted = array_flip( array_map( 'intval', $media_ids ) );
		$found  = $this->collect();
		$refs   = array_filter( $this->refs( $found['by'] ), static fn( array $ref ): bool => isset( $wanted[ $ref['media_id'] ] ) );
		return array(
			'refs'       => array_values( $refs ),
			'unreadable' => $found['unreadable'],
		);
	}

	/**
	 * Call the callbacks one by one, then the whole filter.
	 *
	 * @return array{by: array<string,int[]>, unreadable: string[]}
	 */
	private function collect(): array {
		$by         = array();
		$unreadable = array();
		$hook       = $GLOBALS['wp_filter'][ self::FILTER ] ?? null;
		$callbacks  = $hook instanceof \WP_Hook ? $hook->callbacks : array();
		ksort( $callbacks );
		foreach ( $callbacks as $priority ) {
			foreach ( $priority as $entry ) {
				try {
					$ids = call_user_func( $entry['function'], array() );
				} catch ( Throwable $e ) {
					/* translators: %s: error message */
					$unreadable[] = sprintf( __( 'Code declaring files on the perfum_used_attachment_ids filter failed: %s', 'performant-unused-media' ), $e->getMessage() );
					continue;
				}
				$by[ $this->owner( $entry['function'] ) ] = array_merge( $by[ $this->owner( $entry['function'] ) ] ?? array(), $this->clean( $ids ) );
			}
		}
		$seen = array_merge( array(), ...array_values( $by ) );
		try {
			$all = $this->clean( apply_filters( 'perfum_used_attachment_ids', array() ) );
		} catch ( Throwable $e ) {
			$all = array();
		}
		$rest = array_diff( $all, $seen );
		if ( $rest ) {
			$other        = $this->other();
			$by[ $other ] = array_merge( $by[ $other ] ?? array(), $rest );
		}
		return array(
			'by'         => $by,
			'unreadable' => array_values( array_unique( $unreadable ) ),
		);
	}

	/**
	 * Keep positive whole numbers only.
	 *
	 * @param mixed $ids Whatever a callback returned.
	 * @return int[]
	 */
	private function clean( $ids ): array {
		$out = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) {
				if ( (int) $id > 0 ) {
					$out[] = (int) $id;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Refs for the IDs that are media.
	 *
	 * @param array<string,int[]> $by IDs by declaring name.
	 * @return list<array<string,mixed>>
	 */
	private function refs( array $by ): array {
		$all   = array_merge( array(), ...array_values( $by ) );
		$media = array_flip( $all ? $this->index->attachments_among( $all ) : array() );
		$refs  = array();
		foreach ( $by as $name => $ids ) {
			foreach ( array_unique( $ids ) as $id ) {
				if ( isset( $media[ $id ] ) ) {
					$refs[ $id . '|' . $name ] = array(
						'media_id'  => $id,
						'type'      => 'declared',
						'source_id' => 0,
						/* translators: %s: plugin, theme or code name */
						'label'     => sprintf( __( 'Declared by %s', 'performant-unused-media' ), $name ),
					);
				}
			}
		}
		return array_values( $refs );
	}

	/**
	 * The name of the code that defines a callback.
	 *
	 * @param mixed $callback Callback.
	 */
	private function owner( $callback ): string {
		$file = $this->file_of( $callback );
		if ( '' === $file ) {
			return $this->other();
		}
		$file = wp_normalize_path( $file );
		if ( str_starts_with( $file, wp_normalize_path( PERFUM_DIR ) . '/' ) ) {
			return $this->other(); // Our own files (and their tests) are not a third party.
		}
		$dir = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
		if ( str_starts_with( $file, $dir ) ) {
			return $this->plugin_name( substr( $file, strlen( $dir ) ) ) ?? $this->other();
		}
		$dir = wp_normalize_path( WPMU_PLUGIN_DIR ) . '/';
		if ( str_starts_with( $file, $dir ) ) {
			/* translators: %s: file name */
			return sprintf( __( 'Must-use plugin %s', 'performant-unused-media' ), basename( $file ) );
		}
		foreach ( (array) $GLOBALS['wp_theme_directories'] as $root ) {
			$root = trailingslashit( wp_normalize_path( $root ) );
			if ( str_starts_with( $file, $root ) ) {
				$slug  = explode( '/', substr( $file, strlen( $root ) ) )[0];
				$theme = wp_get_theme( $slug, $root );
				/* translators: %s: theme name */
				return sprintf( __( 'Theme %s', 'performant-unused-media' ), $theme->exists() ? (string) $theme->get( 'Name' ) : $slug );
			}
		}
		return $this->other();
	}

	/**
	 * Plugin Name header of the plugin a relative path belongs to.
	 *
	 * @param string $relative Path under the plugins folder.
	 */
	private function plugin_name( string $relative ): ?string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$folder = explode( '/', $relative )[0];
		foreach ( get_plugins() as $path => $data ) {
			$same = str_contains( $relative, '/' ) ? explode( '/', $path )[0] === $folder : $path === $relative;
			if ( $same && '' !== $data['Name'] ) {
				return $data['Name'];
			}
		}
		return null;
	}

	/**
	 * Source file of a callback; empty when unknown.
	 *
	 * @param mixed $callback Callback.
	 */
	private function file_of( $callback ): string {
		try {
			if ( is_array( $callback ) ) {
				$file = ( new ReflectionMethod( $callback[0], $callback[1] ) )->getFileName();
			} elseif ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				$file = ( new ReflectionMethod( $callback ) )->getFileName();
			} elseif ( is_object( $callback ) && ! $callback instanceof \Closure ) {
				$file = ( new ReflectionMethod( $callback, '__invoke' ) )->getFileName();
			} else {
				$file = ( new ReflectionFunction( $callback ) )->getFileName();
			}
		} catch ( Throwable $e ) {
			return '';
		}
		return is_string( $file ) ? $file : '';
	}

	/**
	 * Name used when the code cannot be traced to a plugin or theme.
	 */
	private function other(): string {
		return __( 'Code on this site', 'performant-unused-media' );
	}
}
