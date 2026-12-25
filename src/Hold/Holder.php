<?php
/**
 * Hold: re-checks the chosen files just before hold or delete (SPEC §9 component 10, F4, F6).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Hold;

use InvalidArgumentException;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Classifier;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Scan\Planner;

/**
 * Asks each source about a few files only, never a full scan (SPEC Must never 4). Unknown means keep.
 */
final class Holder {

	public const MAX_IDS = 20;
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
