<?php
/**
 * Hold: re-checks the chosen files just before hold or delete (SPEC §9 component 10, F4, F6).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Hold;

use InvalidArgumentException;
use Performant\UnusedMedia\Api;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Classifier;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Scan\Planner;

/**
 * Asks each source about a few files only, never a full scan (SPEC Must never 4). Unknown means keep.
 */
final class Holder {

	public const MAX_IDS = 20;
	public const META    = '_perfum_held';
	private const BUDGET = 4.0;

	/**
	 * Media index.
	 *
	 * @var Index
	 */
	private Index $index;

	/**
	 * Results store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Planner, for the sources in scan order.
	 *
	 * @var Planner
	 */
	private Planner $planner;

	/**
	 * Keep the parts.
	 *
	 * @param Index   $index   Index.
	 * @param Store   $store   Store.
	 * @param Planner $planner Planner.
	 */
	public function __construct( Index $index, Store $store, Planner $planner ) {
		$this->index   = $index;
		$this->store   = $store;
		$this->planner = $planner;
	}

	/**
	 * Titles of the files the last release_used() call let go, by media ID.
	 *
	 * @var string[]
	 */
	private array $released_titles = array();

	/**
	 * Hold the Unused files that are still unused now (F4). Writes only the flag.
	 *
	 * @param int[] $ids Media IDs (at most 20).
	 * @return array{held:int[], skipped:array<int,array{id:int,title:string,reason:string}>, held_bytes:int}
	 */
	public function hold( array $ids ): array {
		$ids     = $this->clean( $ids );
		$last    = $this->planner->last();
		$skipped = array();
		$open    = array();
		$sizes   = array();
		foreach ( $ids as $id ) {
			$row = $last ? $this->store->get( (int) $last['id'], $id ) : null;
			if ( ! $row || Store::UNUSED !== $row['state'] ) {
				$skipped[] = $this->skip( $id, __( 'Not Unused in the last scan', 'performant-unused-media' ) );
			} elseif ( get_post_meta( $id, self::META, true ) ) {
				$skipped[] = $this->skip( $id, __( 'Already held', 'performant-unused-media' ) );
			} else {
				$open[]       = $id;
				$sizes[ $id ] = $row['size'];
			}
		}
		$held  = array();
		$bytes = 0;
		foreach ( $open ? $this->recheck( $open ) : array() as $id => $now ) {
			if ( Store::UNUSED === $now['state'] ) {
				update_post_meta( $id, self::META, time() );
				$held[] = $id;
				$bytes += $sizes[ $id ];
			} elseif ( Store::USED === $now['state'] ) {
				/* translators: %s: where the file is used. */
				$skipped[] = $this->skip( $id, sprintf( __( 'Now in use: %s', 'performant-unused-media' ), $now['place'] ) );
			} else {
				/* translators: %s: why the file cannot be judged. */
				$skipped[] = $this->skip( $id, sprintf( __( "Can't tell now: %s", 'performant-unused-media' ), Api::cause_text( $now['cause'] ) ) );
			}
		}
		return array(
			'held'       => $held,
			'skipped'    => $skipped,
			'held_bytes' => $bytes,
		);
	}

	/**
	 * Remove the hold flag, nothing else (F5). Always allowed.
	 *
	 * @param int[] $ids Media IDs.
	 * @return array{restored:int[], skipped:array<int,array{id:int,title:string,reason:string}>}
	 */
	public function restore( array $ids ): array {
		$restored = array();
		$skipped  = array();
		foreach ( $this->clean( $ids ) as $id ) {
			if ( metadata_exists( 'post', $id, self::META ) ) {
				delete_post_meta( $id, self::META );
				$restored[] = $id;
			} else {
				$skipped[] = $this->skip( $id, __( 'Not held', 'performant-unused-media' ) );
			}
		}
		return array(
			'restored' => $restored,
			'skipped'  => $skipped,
		);
	}

	/**
	 * Let go of held files the scan found Used (F4). Call until it returns 0.
	 *
	 * @param int $scan_id Scan.
	 * @param int $limit   Most to release.
	 * @return int How many were released.
	 */
	public function release_used( int $scan_id, int $limit ): int {
		$this->released_titles = array();
		$ids                   = array_values( array_filter( $this->store->used_held( $scan_id, $limit ), static fn( int $id ): bool => $id > 0 ) );
		foreach ( $ids as $id ) {
			$this->released_titles[ $id ] = wp_strip_all_tags( get_the_title( $id ) );
			delete_post_meta( $id, self::META );
		}
		return count( $ids );
	}

	/**
	 * Titles from the last release_used() call.
	 *
	 * @return string[]
	 */
	public function released_titles(): array {
		return array_values( $this->released_titles );
	}

	/**
	 * Distinct positive integers.
	 *
	 * @param array<mixed> $ids IDs.
	 * @return int<1,max>[]
	 */
	private function clean( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * One skipped entry.
	 *
	 * @param int    $id     Media ID.
	 * @param string $reason Reason.
	 * @return array{id:int,title:string,reason:string}
	 */
	private function skip( int $id, string $reason ): array {
		return array(
			'id'     => $id,
			'title'  => wp_strip_all_tags( get_the_title( $id ) ),
			'reason' => $reason,
		);
	}

	/**
	 * The state of each file now, read fresh from the site.
	 *
	 * @param int[] $ids Media IDs (at most 20).
	 * @return array<int,array{state:string,cause:string,place:string}>
	 * @throws InvalidArgumentException With more than 20 IDs.
	 */
	public function recheck( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( count( $ids ) > self::MAX_IDS ) {
			throw new InvalidArgumentException( 'At most 20 files can be re-checked at once.' );
		}
		$deadline = microtime( true ) + self::BUDGET;
		$result   = array();
		$open     = array();
		foreach ( $ids as $id ) {
			$early = $this->early_state( $id );
			if ( null !== $early ) {
				$result[ $id ] = $early;
			} else {
				$open[] = $id;
			}
		}
		$unreadable = array();
		foreach ( $this->sources() as $source ) {
			if ( ! $open ) {
				break;
			}
			if ( microtime( true ) > $deadline ) {
				foreach ( $open as $id ) {
					$result[ $id ] = $this->state( Store::CANT_TELL, 'incomplete' );
				}
				$open = array();
				break;
			}
			$answer = $source->recheck( $open ); // @phpstan-ignore method.notFound
			$first  = array();
			foreach ( $answer['refs'] as $ref ) {
				$first[ (int) $ref['media_id'] ] ??= (string) $ref['label'];
			}
			foreach ( $first as $id => $label ) {
				$result[ $id ] = $this->state( Store::USED, '', $label );
			}
			$open = array_values( array_diff( $open, array_keys( $first ) ) );
			if ( $answer['unreadable'] ) {
				$unreadable = array_merge( $unreadable, $open );
			}
		}
		foreach ( $open as $id ) {
			$result[ $id ] = in_array( $id, $unreadable, true ) ? $this->state( Store::CANT_TELL, 'unreadable' ) : $this->state( Store::UNUSED, '' );
		}
		$ordered = array();
		foreach ( $ids as $id ) {
			$ordered[ $id ] = $result[ $id ];
		}
		return $ordered;
	}

	/**
	 * Cases decided without a source: gone, missing file, builder, attached.
	 *
	 * @param int $id Media ID.
	 * @return array{state:string,cause:string,place:string}|null
	 */
	private function early_state( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return $this->state( 'gone', '' );
		}
		$path = get_attached_file( $id );
		if ( ! $path || ! file_exists( $path ) ) {
			return $this->state( Store::CANT_TELL, 'missing_file' );
		}
		if ( ( new Classifier( $this->index, $this->store ) )->untested_builders() ) {
			return $this->state( Store::CANT_TELL, 'builder' );
		}
		$parent = $post->post_parent ? get_post( (int) $post->post_parent ) : null;
		if ( $parent && 'attachment' !== $parent->post_type ) {
			/* translators: %s: title of the post the file was uploaded to. */
			$label = sprintf( __( 'Attached to %s', 'performant-unused-media' ), '' === $parent->post_title ? __( '(no title)', 'performant-unused-media' ) : $parent->post_title );
			return $this->state( Store::USED, '', $label );
		}
		return null;
	}

	/**
	 * Source objects in scan order, those that exist.
	 *
	 * @return object[]
	 */
	private function sources(): array {
		$out = array();
		foreach ( $this->planner->source_classes() as $class ) {
			$out[] = new $class( $this->index, $this->store );
		}
		return $out;
	}

	/**
	 * One result.
	 *
	 * @param string $state State.
	 * @param string $cause Cause.
	 * @param string $place Where it is used.
	 * @return array{state:string,cause:string,place:string}
	 */
	private function state( string $state, string $cause, string $place = '' ): array {
		return array(
			'state' => $state,
			'cause' => $cause,
			'place' => $place,
		);
	}
}
