<?php
/**
 * Scan phase: Used, Unused or Can't tell, with the cause (SPEC §9 component 8, F2, F3).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Scan;

use Performant\UnusedMedia\Results\Store;

/**
 * Runs after every source: adds "Attached to" evidence, then sets each file's state.
 * Unknown means keep: a missing file, an untested builder or an unreadable source gives "Can't tell".
 */
final class Classifier {

	private const BATCH = 500;

	/**
	 * Builders known to the scan, by the constant each defines when active: name => [constant, tested].
	 * WordPress core and WooCommerce need no entry: the sources read them.
	 */
	private const BUILDERS = array(
		'Elementor'      => array( 'ELEMENTOR_VERSION', true ),
		'Divi'           => array( 'ET_BUILDER_VERSION', false ),
		'Beaver Builder' => array( 'FL_BUILDER_VERSION', false ),
		'Bricks'         => array( 'BRICKS_VERSION', false ),
		'Oxygen'         => array( 'CT_VERSION', false ),
	);

	/**
	 * The media index.
	 *
	 * @var Index
	 */
	private Index $index;

	/**
	 * The results store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Keep the index and store.
	 *
	 * @param Index $index Index.
	 * @param Store $store Store.
	 */
	public function __construct( Index $index, Store $store ) {
		$this->index = $index;
		$this->store = $store;
	}

	/**
	 * Number of files to classify.
	 */
	public function total(): int {
		return $this->index->count();
	}

	/**
	 * Classify one batch of files after the cursor, in ascending ID order.
	 *
	 * @param int                 $after    Last media ID handled.
	 * @param float               $deadline Unused: a batch of 500 is two queries and one UPDATE per state.
	 * @param array<string,mixed> $scan     Scan data.
	 * @return array<string,mixed>
	 */
	public function batch( int $after, float $deadline, array $scan ): array {
		unset( $deadline );
		$scan_id  = (int) $scan['id'];
		$entries  = $this->index->entries( $after, self::BATCH );
		$builders = (array) ( $scan['builders'] ?? array() );
		$result   = array();
		if ( 0 === $after ) {
			$found          = $this->untested_builders();
			$builders       = array_merge( $builders, $found );
			$result['data'] = array( 'builders' => $found );
		}
		$refs   = $this->attached_refs( $entries );
		$counts = $this->store->evidence_counts( $scan_id, array_column( $entries, 'id' ) );
		foreach ( $refs as $ref ) {
			$counts[ $ref['media_id'] ] = ( $counts[ $ref['media_id'] ] ?? 0 ) + 1;
		}
		$site_cause = $builders ? 'builder' : ( (int) ( $scan['unreadable_count'] ?? 0 ) > 0 ? 'unreadable' : '' );
		$states     = array();
		foreach ( $entries as $entry ) {
			$states[ $entry['id'] ] = $this->state( $counts[ $entry['id'] ] ?? 0, $entry['missing'], $site_cause );
		}
		$this->store->set_states( $scan_id, $states );

		return array_merge(
			$result,
			array(
				'next'     => $entries ? (int) end( $entries )['id'] : $after,
				'done'     => count( $entries ),
				'finished' => count( $entries ) < self::BATCH,
				'refs'     => $refs,
			)
		);
	}

	/**
	 * Names of the active builders the scan cannot read, after the perfum_untested_builders filter.
	 *
	 * @return string[]
	 */
	public function untested_builders(): array {
		$names = array_keys( array_filter( $this->builders(), static fn( bool $tested ) => ! $tested ) );
		/**
		 * Filters the active page builders whose media the scan cannot read (SPEC §9, §11).
		 * Any name here turns files not found Used into "Can't tell".
		 *
		 * @param string[] $names Builder names.
		 */
		$names = apply_filters( 'perfum_untested_builders', $names );
		return array_values( array_unique( array_filter( array_map( 'strval', (array) $names ) ) ) );
	}

	/**
	 * Every active builder the plugin knows, and whether it is tested (for diagnostics).
	 *
	 * @return array<string,bool>
	 */
	public function builders(): array {
		$out = array();
		foreach ( self::BUILDERS as $name => list( $constant, $tested ) ) {
			if ( defined( $constant ) ) {
				$out[ $name ] = $tested;
			}
		}
		return $out;
	}

	/**
	 * State and cause of one file; first match wins (the file's own cause before the site-wide ones).
	 *
	 * @param int    $evidence   Places found.
	 * @param bool   $missing    Local file absent.
	 * @param string $site_cause 'builder', 'unreadable' or ''.
	 * @return array{state:string, cause:string}
	 */
	private function state( int $evidence, bool $missing, string $site_cause ): array {
		if ( $evidence > 0 ) {
			return array(
				'state' => Store::USED,
				'cause' => '',
			);
		}
		if ( $missing ) {
			$site_cause = 'missing_file';
		}
		return array(
			'state' => '' === $site_cause ? Store::UNUSED : Store::CANT_TELL,
			'cause' => $site_cause,
		);
	}

	/**
	 * "Attached to" evidence for files whose parent post exists and is not an attachment (F2).
	 *
	 * @param array<int, array{id:int, parent:int, file:string, size:int, missing:bool}> $entries Files.
	 * @return list<array{media_id:int, type:string, source_id:int, label:string}>
	 */
	private function attached_refs( array $entries ): array {
		$parents = array_values( array_unique( array_filter( array_column( $entries, 'parent' ) ) ) );
		if ( ! $parents ) {
			return array();
		}
		_prime_post_caches( $parents, false, false );
		$refs = array();
		foreach ( $entries as $entry ) {
			$post = $entry['parent'] ? get_post( $entry['parent'] ) : null;
			if ( ! $post || 'attachment' === $post->post_type ) {
				continue;
			}
			$refs[] = array(
				'media_id'  => $entry['id'],
				'type'      => 'attached',
				'source_id' => (int) $post->ID,
				/* translators: %s: title of the post the file was uploaded to. */
				'label'     => sprintf( __( 'Attached to %s', 'performant-unused-media' ), $this->title( $post ) ),
			);
		}
		return $refs;
	}

	/**
	 * A post's title with its status when it is not live.
	 *
	 * @param \WP_Post $post Post.
	 */
	private function title( \WP_Post $post ): string {
		$title = '' === $post->post_title ? __( '(no title)', 'performant-unused-media' ) : $post->post_title;
		if ( 'revision' === $post->post_type ) {
			return $title . ' ' . __( '(revision)', 'performant-unused-media' );
		}
		if ( 'trash' === $post->post_status ) {
			return $title . ' ' . __( '(in trash)', 'performant-unused-media' );
		}
		if ( 'draft' === $post->post_status ) {
			return $title . ' ' . __( '(draft)', 'performant-unused-media' );
		}
		return $title;
	}
}
