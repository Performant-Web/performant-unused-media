<?php
/**
 * The scan job: ordered phases, cursors and per-scan data (SPEC §9 component 1, F1).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Scan;

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Hold\Holder;
use Performant\UnusedMedia\Results\Store;
use WP_Error;

/**
 * Runs one batch per step through purge, index, the source phases, classify and retire.
 * A source phase is a class built as `new $class( Index, Store )` with `total()` and
 * `batch( int $after, float $deadline, array $scan )`; a class that does not exist yet is skipped,
 * so each source arrives in its own file without editing this one.
 */
final class Planner {

	public const JOB = 'scan';

	/** Largest post content or meta value read, in bytes (2 MB; SPEC §15 item 4). */
	public const READ_LIMIT = 2097152;

	private const INDEX_BATCH   = 500;
	private const PURGE_BATCH   = 5000;
	private const RELEASE_BATCH = 500;
	private const KEEP_LABELS   = 20;
	private const PROTECTED_KEY = array( 'id', 'started', 'phase', 'phase_index', 'phase_count', 'sources', 'unreadable', 'unreadable_count' );

	/**
	 * Phases between index and retire: name => class.
	 *
	 * @var array<string,string>
	 */
	private array $phase_map;

	/**
	 * Set the phases.
	 *
	 * @param array<string,string>|null $phase_map Source and classify phases, in order (default: SPEC §9).
	 */
	public function __construct( ?array $phase_map = null ) {
		$ns              = 'Performant\\UnusedMedia\\';
		$this->phase_map = $phase_map ?? array(
			'content'     => $ns . 'Sources\\Content',
			'meta'        => $ns . 'Sources\\Meta',
			'options'     => $ns . 'Sources\\Options',
			'woocommerce' => $ns . 'Sources\\WooCommerce',
			'declared'    => $ns . 'Sources\\Declared',
			'classify'    => $ns . 'Scan\\Classifier',
		);
	}

	/**
	 * Register the job with the runner.
	 *
	 * @param int $time_limit Seconds per step.
	 */
	public function register( int $time_limit = 5 ): void {
		Jobs::register(
			self::JOB,
			array(
				'time_limit' => $time_limit,
				'callback'   => array( $this, 'step' ),
			)
		);
	}

	/**
	 * Start a scan: writes its data and schedules the first step; reads no media.
	 *
	 * @return true|WP_Error
	 */
	public function start() {
		$data    = Jobs::data( self::JOB );
		$started = Jobs::start( self::JOB );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$phases          = $this->phases();
		$sources         = array_values( array_diff( array_slice( $phases, 2, -1 ), array( 'classify' ) ) );
		$data['current'] = array(
			'id'               => 1 + max( (int) ( $data['last']['id'] ?? 0 ), (int) ( $data['current']['id'] ?? 0 ) ),
			'started'          => time(),
			'phase'            => $phases[0],
			'phase_index'      => 1,
			'phase_count'      => count( $phases ),
			'sources'          => $sources,
			'unreadable'       => array(),
			'unreadable_count' => 0,
			'builders'         => array(),
		);
		Jobs::set_data( self::JOB, $data );
		return true;
	}

	/**
	 * Stop after the current batch; the previous result stays.
	 */
	public function cancel(): bool {
		return Jobs::cancel( self::JOB );
	}

	/**
	 * Continue a failed scan from its saved phase and cursor.
	 */
	public function resume(): bool {
		return Jobs::resume( self::JOB );
	}

	/**
	 * The last finished scan's summary.
	 *
	 * @return array<string,mixed>|null
	 */
	public function last(): ?array {
		$last = Jobs::data( self::JOB )['last'] ?? null;
		return is_array( $last ) ? $last : null;
	}

	/**
	 * Where the scan is, in plain terms.
	 *
	 * @return array<string,mixed>
	 */
	public function status(): array {
		$job     = Jobs::status( self::JOB );
		$current = $job['data']['current'] ?? array();
		$cursor  = is_array( $job['cursor'] ) ? $job['cursor'] : array();
		$phase   = (string) ( $current['phase'] ?? '' );
		return array(
			'state'       => $job['state'],
			'error'       => $job['error'],
			'phase'       => $phase,
			'phase_label' => $this->label( $phase ),
			'phase_index' => (int) ( $current['phase_index'] ?? 0 ),
			'phase_count' => (int) ( $current['phase_count'] ?? 0 ),
			'done'        => (int) ( $cursor['done'] ?? 0 ),
			'total'       => $job['total'],
			'last'        => $job['data']['last'] ?? null,
		);
	}

	/**
	 * One batch (the Jobs callback).
	 *
	 * @param mixed               $cursor   Saved {phase, after, done} or null.
	 * @param array<string,mixed> $args     Unused.
	 * @param float               $deadline microtime() after which a phase stops.
	 * @param array<string,mixed> $data     Scan data.
	 * @return array<string,mixed>
	 */
	public function step( $cursor, array $args, float $deadline, array $data ): array {
		unset( $args );
		$phases = $this->phases();
		$phase  = is_array( $cursor ) ? (string) $cursor['phase'] : $phases[0];
		$after  = is_array( $cursor ) ? (int) $cursor['after'] : 0;
		$done   = is_array( $cursor ) ? (int) $cursor['done'] : 0;
		$store  = new Store();
		$scan   = $data['current'];

		if ( 'purge' === $phase ) {
			$kept = array_filter( array( (int) ( $data['last']['id'] ?? 0 ) ) );
			$r    = array( 'finished' => 0 === $store->purge( $kept, self::PURGE_BATCH ) );
		} elseif ( 'index' === $phase ) {
			$r = $this->index_batch( new Index(), $store, (int) $scan['id'], $after );
		} elseif ( 'retire' === $phase ) {
			$r = $this->retire_batch( $scan, $data, $store );
		} else {
			$name   = $this->phase_map[ $phase ];
			$source = new $name( new Index(), $store ); // Phase contract: see the class comment.
			$total  = $source->total(); // @phpstan-ignore method.notFound
			$r      = array_merge( array( 'total' => $total ), $source->batch( $after, $deadline, $scan ) ); // @phpstan-ignore method.notFound
			$store->add_evidence( (int) $scan['id'], $r['refs'] ?? array() );
			$scan = $this->absorb( $scan, $r );
		}

		$end   = ! empty( $r['finished'] );
		$final = $end && 'retire' === $phase;
		$last  = count( $phases ) - 1;
		$at    = (int) array_search( $phase, $phases, true );
		$done += (int) ( $r['done'] ?? 0 );
		$after = (int) ( $r['next'] ?? $after );
		if ( $end && $at < $last ) {
			$phase = $phases[ $at + 1 ];
			$after = 0;
			$done  = 0;
			++$at;
		}
		$scan['phase']       = $phase;
		$scan['phase_index'] = $at + 1;
		$data['current']     = $scan;
		return array(
			'cursor'   => array(
				'phase' => $phase,
				'after' => $after,
				'done'  => $done,
			),
			'done'     => 0,
			'total'    => (int) ( $r['total'] ?? 0 ),
			'finished' => $final,
			'data'     => $data,
		);
	}

	/**
	 * One batch of the retire phase: release held files now Used, then summarise, then purge old rows.
	 *
	 * @param array<string,mixed> $scan  Scan data, updated.
	 * @param array<string,mixed> $data  Job data, updated.
	 * @param Store               $store Store.
	 * @return array{finished:bool}
	 */
	private function retire_batch( array &$scan, array &$data, Store $store ): array {
		if ( (int) ( $data['last']['id'] ?? 0 ) === (int) $scan['id'] ) {
			return array( 'finished' => 0 === $store->purge( array( (int) $scan['id'] ), self::PURGE_BATCH ) );
		}
		$holder   = new Holder( new Index(), $store, $this );
		$released = $holder->release_used( (int) $scan['id'], self::RELEASE_BATCH );
		if ( $released ) {
			$was              = $scan['released'] ?? array(
				'count'  => 0,
				'titles' => array(),
			);
			$scan['released'] = array(
				'count'  => $was['count'] + $released,
				'titles' => array_slice( array_merge( $was['titles'], $holder->released_titles() ), 0, self::KEEP_LABELS ),
			);
		} else {
			$data['last'] = $this->summary( $scan, $store );
		}
		return array( 'finished' => false );
	}

	/**
	 * One batch of the index phase: list media and write the starting rows.
	 *
	 * @param Index $index   Index.
	 * @param Store $store   Store.
	 * @param int   $scan_id Scan.
	 * @param int   $after   Last media ID handled.
	 * @return array{done:int, next:int, finished:bool, total:int}
	 */
	private function index_batch( Index $index, Store $store, int $scan_id, int $after ): array {
		$entries = $index->entries( $after, self::INDEX_BATCH );
		$rows    = array();
		foreach ( $entries as $entry ) {
			$rows[] = array(
				'media_id' => $entry['id'],
				'size'     => $entry['size'],
			);
		}
		$store->insert_rows( $scan_id, $rows );
		return array(
			'done'     => count( $entries ),
			'next'     => $entries ? (int) end( $entries )['id'] : $after,
			'finished' => count( $entries ) < self::INDEX_BATCH,
			'total'    => $index->count(),
		);
	}

	/**
	 * The source classes in scan order (for re-checking a few files), only those that exist.
	 *
	 * @return string[]
	 */
	public function source_classes(): array {
		$out = array();
		foreach ( $this->phases() as $name ) {
			if ( isset( $this->phase_map[ $name ] ) && 'classify' !== $name ) {
				$out[ $name ] = $this->phase_map[ $name ];
			}
		}
		return $out;
	}

	/**
	 * Active phases in order: purge, index, sources that exist, retire.
	 *
	 * @return string[]
	 */
	private function phases(): array {
		$phases = array( 'purge', 'index' );
		foreach ( $this->phase_map as $name => $class ) {
			if ( 'woocommerce' === $name && ! class_exists( 'WooCommerce' ) ) {
				continue;
			}
			if ( class_exists( $class ) ) {
				$phases[] = $name;
			}
		}
		$phases[] = 'retire';
		return $phases;
	}

	/**
	 * Add a batch's unreadable labels and data to the scan data.
	 *
	 * @param array<string,mixed> $scan   Scan data.
	 * @param array<string,mixed> $result Batch result.
	 * @return array<string,mixed>
	 */
	private function absorb( array $scan, array $result ): array {
		$labels = $result['unreadable'] ?? array();
		if ( $labels ) {
			$scan['unreadable']        = array_slice( array_merge( $scan['unreadable'], $labels ), 0, self::KEEP_LABELS );
			$scan['unreadable_count'] += count( $labels );
		}
		foreach ( $result['data'] ?? array() as $key => $value ) {
			if ( in_array( $key, self::PROTECTED_KEY, true ) ) {
				continue;
			}
			$scan[ $key ] = 'builders' === $key ? array_values( array_unique( array_merge( $scan['builders'], (array) $value ) ) ) : $value;
		}
		return $scan;
	}

	/**
	 * The finished scan's summary.
	 *
	 * @param array<string,mixed> $scan  Scan data.
	 * @param Store               $store Store.
	 * @return array<string,mixed>
	 */
	private function summary( array $scan, Store $store ): array {
		return array(
			'id'               => $scan['id'],
			'started'          => $scan['started'],
			'finished'         => time(),
			'counts'           => $store->counts( (int) $scan['id'] ),
			'unused_bytes'     => $store->unused_bytes( (int) $scan['id'] ),
			'held'             => $store->held_count( (int) $scan['id'] ),
			'sources'          => $scan['sources'],
			'unreadable'       => $scan['unreadable'],
			'unreadable_count' => $scan['unreadable_count'],
			'builders'         => $scan['builders'],
			'released'         => $scan['released'] ?? array(
				'count'  => 0,
				'titles' => array(),
			),
		);
	}

	/**
	 * Plain-words label of a phase.
	 *
	 * @param string $phase Phase name.
	 */
	private function label( string $phase ): string {
		$labels = array(
			'purge'       => __( 'Tidying up', 'performant-unused-media' ),
			'index'       => __( 'Listing media', 'performant-unused-media' ),
			'content'     => __( 'Reading post content', 'performant-unused-media' ),
			'meta'        => __( 'Reading post meta', 'performant-unused-media' ),
			'options'     => __( 'Reading settings and widgets', 'performant-unused-media' ),
			'woocommerce' => __( 'Reading WooCommerce images', 'performant-unused-media' ),
			'declared'    => __( 'Reading declared files', 'performant-unused-media' ),
			'classify'    => __( 'Sorting the results', 'performant-unused-media' ),
			'retire'      => __( 'Tidying up', 'performant-unused-media' ),
		);
		return $labels[ $phase ] ?? ( '' === $phase ? '' : __( 'Reading data', 'performant-unused-media' ) );
	}
}
