<?php
/**
 * Gives each listed orphan file its state and places by searching the database for its path (SPEC §9 component 15, F9).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Orphans;

use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Classifier;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Sources\Content;
use Performant\UnusedMedia\Sources\Meta;
use RuntimeException;
use Throwable;

/**
 * Reads only: post content, post meta and options whose value mentions the uploads folder, by ID cursor.
 * An orphan has no media ID, so only sources that name a path can find it.
 *
 * @phpstan-type Row object{id:string,name:string,value:string,value_length:string,post_title:string,post_type:string,post_status:string,post_parent:string}
 */
final class References {

	public const MAX_PLACES = 20;

	private const CLASSIFY_BATCH = 500;
	private const NEXT_PHASE     = array(
		'refs_content' => 'refs_meta',
		'refs_meta'    => 'refs_options',
		'refs_options' => 'classify',
	);

	/**
	 * Rows read per step: posts, meta, options.
	 *
	 * @var array{posts:int,meta:int,options:int}
	 */
	private array $limits;

	/**
	 * The media index.
	 *
	 * @var Index
	 */
	private Index $index;

	/**
	 * Reads uploads paths in post content.
	 *
	 * @var Content
	 */
	private Content $content;

	/**
	 * Reads values of any shape.
	 *
	 * @var Meta
	 */
	private Meta $meta;

	/**
	 * Knows the untested builders.
	 *
	 * @var Classifier
	 */
	private Classifier $classifier;

	/**
	 * Build the readers.
	 *
	 * @param array<string,int> $limits Optional posts, meta and options per step (SPEC §10).
	 */
	public function __construct( array $limits = array() ) {
		$store            = new Store();
		$this->index      = new Index();
		$this->content    = new Content( $this->index, $store );
		$this->meta       = new Meta( $this->index, $store );
		$this->classifier = new Classifier( $this->index, $store );
		$this->limits     = array(
			'posts'   => max( 1, (int) ( $limits['posts'] ?? 100 ) ),
			'meta'    => max( 1, (int) ( $limits['meta'] ?? 500 ) ),
			'options' => max( 1, (int) ( $limits['options'] ?? 500 ) ),
		);
	}

	/**
	 * One batch of a references phase.
	 *
	 * @param string              $phase    refs_content, refs_meta, refs_options or classify.
	 * @param int                 $cursor   Last ID handled in the phase.
	 * @param float               $deadline Time the step must end by.
	 * @param array<string,mixed> $data     The job's data.
	 * @return array<string,mixed>
	 */
	public function step( string $phase, int $cursor, float $deadline, array $data ): array {
		$scan_id = (int) ( $data['scan_id'] ?? 0 );
		if ( 'classify' === $phase ) {
			$last = $this->classify( $scan_id, $cursor, $data );
		} else {
			$last = $this->read( $phase, $scan_id, $cursor, $deadline, $data );
		}
		if ( null !== $last ) {
			return array(
				'cursor' => $last,
				'data'   => $data,
			);
		}
		if ( 'classify' === $phase ) {
			$data['phase'] = 'done';
			return array(
				'cursor'   => $cursor,
				'data'     => $data,
				'finished' => true,
			);
		}
		$data['phase'] = self::NEXT_PHASE[ $phase ];
		return array(
			'cursor' => 0,
			'data'   => $data,
		);
	}

	/**
	 * Read one batch of a source and store the places it found.
	 *
	 * @param string              $phase    Phase.
	 * @param int                 $scan_id  Listing.
	 * @param int                 $cursor   Last ID.
	 * @param float               $deadline End time.
	 * @param array<string,mixed> $data     Job data (the first unreadable value is noted).
	 * @return int|null The new cursor, or null when the source is read to its end.
	 */
	private function read( string $phase, int $scan_id, int $cursor, float $deadline, array &$data ): ?int {
		$rows    = $this->rows( $phase, $cursor );
		$hits    = array();
		$last    = $cursor;
		$stopped = false;
		foreach ( $rows as $row ) {
			if ( microtime( true ) >= $deadline && $last > $cursor ) {
				$stopped = true;
				break;
			}
			$last = (int) $row->id;
			$this->collect( $phase, $row, $hits, $data );
		}
		$this->store_places( $scan_id, $hits );
		return ( ! $stopped && count( $rows ) < $this->limit( $phase ) ) ? null : $last;
	}

	/**
	 * Rows per step for a phase.
	 *
	 * @param string $phase Phase.
	 */
	private function limit( string $phase ): int {
		$keys = array(
			'refs_content' => 'posts',
			'refs_meta'    => 'meta',
			'refs_options' => 'options',
		);
		return $this->limits[ $keys[ $phase ] ];
	}

	/**
	 * Find the listed paths in one row and add its label to each.
	 *
	 * @param string                          $phase Phase.
	 * @param object                          $row   Row.
	 * @param array<string,array<int,string>> $hits  Path => labels (updated).
	 * @param array<string,mixed>             $data  Job data.
	 *
	 * @phpstan-param Row $row
	 */
	private function collect( string $phase, object $row, array &$hits, array &$data ): void {
		$label = $this->label( $phase, $row );
		if ( (int) $row->value_length > Planner::READ_LIMIT ) {
			$this->note_unread( $data, sprintf( /* translators: %s: where the value is */ __( '%s is over 2 MB', 'performant-unused-media' ), $label ) );
			return;
		}
		$paths = array();
		if ( 'refs_content' === $phase ) {
			$paths = $this->content->paths( (string) $row->value );
		} else {
			$found = array(
				'ids'   => array(),
				'paths' => array(),
			);
			if ( ! $this->meta->read_value( (string) $row->value, $found ) ) {
				$this->note_unread( $data, sprintf( /* translators: %s: where the value is */ __( '%s could not be read', 'performant-unused-media' ), $label ) );
				return;
			}
			$paths = $found['paths'];
		}
		foreach ( array_unique( $paths ) as $path ) {
			$hits[ $path ][] = $label;
		}
	}

	/**
	 * The place label for a row, in the scan's own words.
	 *
	 * @param string $phase Phase.
	 * @param object $row   Row.
	 *
	 * @phpstan-param Row $row
	 */
	private function label( string $phase, object $row ): string {
		if ( 'refs_options' === $phase ) {
			/* translators: %s: option name */
			return sprintf( __( 'Option %s', 'performant-unused-media' ), $row->name );
		}
		list( $title, $suffix ) = Content::title_and_state( $row );
		if ( 'refs_meta' === $phase ) {
			/* translators: 1: custom field name, 2: post title */
			return sprintf( __( 'Post meta %1$s on %2$s', 'performant-unused-media' ), $row->name, $title . $suffix );
		}
		/* translators: %s: post title and state */
		return sprintf( __( 'Post: %s', 'performant-unused-media' ), $title . $suffix );
	}

	/**
	 * Rows after the cursor whose value mentions the uploads path; each has id, value, value_length and a name.
	 *
	 * @param string $phase  Phase.
	 * @param int    $cursor Last ID.
	 * @return object[]
	 *
	 * @phpstan-return Row[]
	 */
	private function rows( string $phase, int $cursor ): array {
		global $wpdb;
		$path = (string) wp_parse_url( (string) wp_get_upload_dir()['baseurl'], PHP_URL_PATH );
		$like = array( '%' . $wpdb->esc_like( $path ) . '%', '%' . $wpdb->esc_like( str_replace( '/', '\\/', $path ) ) . '%' );
		$max  = Planner::READ_LIMIT;
		if ( 'refs_content' === $phase ) {
			$sql = "SELECT ID AS id, post_title, post_type, post_status, post_parent, '' AS name, LENGTH(post_content) AS value_length, IF(LENGTH(post_content) > %d, '', post_content) AS value
				FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'attachment' AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY ID ASC LIMIT %d";
		} elseif ( 'refs_meta' === $phase ) {
			$sql = "SELECT m.meta_id AS id, m.meta_key AS name, p.post_title, p.post_type, p.post_status, p.post_parent, LENGTH(m.meta_value) AS value_length, IF(LENGTH(m.meta_value) > %d, '', m.meta_value) AS value
				FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_id > %d AND (m.meta_value LIKE %s OR m.meta_value LIKE %s) ORDER BY m.meta_id ASC LIMIT %d";
		} else {
			$sql = "SELECT option_id AS id, option_name AS name, LENGTH(option_value) AS value_length, IF(LENGTH(option_value) > %d, '', option_value) AS value
				FROM {$wpdb->options} WHERE option_id > %d AND option_name NOT LIKE 'perfum\\_%%' AND (option_value LIKE %s OR option_value LIKE %s) ORDER BY option_id ASC LIMIT %d";
		}
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $max, $cursor, $like[0], $like[1], $this->limit( $phase ) ) ); // phpcs:ignore WordPress.DB
		$this->check_error();
		return (array) $rows;
	}

	/**
	 * Add labels to the listed rows whose path was found (exact, byte-equal match).
	 *
	 * @param int                             $scan_id Listing.
	 * @param array<string,array<int,string>> $hits    Path => labels.
	 *
	 * @throws Throwable When a write fails; the rows already written are put back first.
	 */
	private function store_places( int $scan_id, array $hits ): void {
		global $wpdb;
		if ( ! $hits ) {
			return;
		}
		$table = Lifecycle::table( 'orphans' );
		$paths = array_map( 'strval', array_keys( $hits ) );
		$marks = implode( ',', array_fill( 0, count( $paths ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, path, places, places_count FROM {$table} WHERE scan_id = %d AND path IN ({$marks})", array_merge( array( $scan_id ), $paths ) ) ); // phpcs:ignore WordPress.DB
		$this->check_error();
		$written = array();
		try {
			foreach ( (array) $rows as $row ) {
				$this->write_places( $table, $row, $hits[ $row->path ] );
				$written[] = $row;
			}
		} catch ( Throwable $e ) {
			// The failed step is run again from the same cursor, so these rows would count its places twice.
			foreach ( $written as $row ) {
				$this->write_places( $table, $row, array() );
			}
			throw $e;
		}
	}

	/**
	 * Set one row's places to its stored places plus the new labels; with no new labels, the stored ones.
	 *
	 * @param string            $table  Orphans table.
	 * @param object            $row    Row as read before the batch (id, places, places_count).
	 * @param array<int,string> $labels Labels to add.
	 *
	 * @phpstan-param object{id:string,places:string,places_count:string} $row
	 */
	private function write_places( string $table, object $row, array $labels ): void {
		global $wpdb;
		$kept   = array_slice( array_merge( (array) json_decode( (string) $row->places, true ), $labels ), 0, self::MAX_PLACES );
		$update = array(
			'places'       => wp_json_encode( $kept ),
			'places_count' => (int) $row->places_count + count( $labels ),
		);
		$wpdb->update( $table, $update, array( 'id' => (int) $row->id ) ); // phpcs:ignore WordPress.DB
		$this->check_error();
	}

	/**
	 * Give one batch of rows their final state.
	 *
	 * @param int                 $scan_id Listing.
	 * @param int                 $cursor  Last row ID done.
	 * @param array<string,mixed> $data    Job data.
	 * @return int|null The last ID of the batch, or null when no rows are left.
	 */
	private function classify( int $scan_id, int $cursor, array $data ): ?int {
		global $wpdb;
		$table = Lifecycle::table( 'orphans' );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE scan_id = %d AND id > %d ORDER BY id ASC LIMIT %d", $scan_id, $cursor, self::CLASSIFY_BATCH ) ); // phpcs:ignore WordPress.DB
		$this->check_error();
		if ( ! $ids ) {
			return null;
		}
		$last = (int) end( $ids );
		$cond = $wpdb->prepare( 'scan_id = %d AND id > %d AND id <= %d', $scan_id, $cursor, $last );
		$wpdb->query( "UPDATE {$table} SET state = 'referenced', cause = '' WHERE {$cond} AND places_count > 0" ); // phpcs:ignore WordPress.DB
		$this->check_error();
		list( $state, $cause ) = $this->unreferenced_state( $data );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = %s, cause = %s WHERE {$cond} AND places_count = 0", $state, mb_substr( $cause, 0, Store::LABEL_LENGTH ) ) ); // phpcs:ignore WordPress.DB
		$this->check_error();
		return $last;
	}

	/**
	 * State and cause for a file nothing mentioned (F3).
	 *
	 * @param array<string,mixed> $data Job data.
	 * @return array{0:string,1:string}
	 */
	private function unreferenced_state( array $data ): array {
		$builders = $this->classifier->untested_builders();
		if ( $builders ) {
			/* translators: %s: builder names */
			return array( 'cant_tell', sprintf( __( '%s is active and not tested, so this file may be used.', 'performant-unused-media' ), implode( ', ', $builders ) ) );
		}
		if ( ! empty( $data['unread'] ) ) {
			/* translators: %s: where the value is */
			return array( 'cant_tell', sprintf( __( 'Could not read: %s', 'performant-unused-media' ), $data['unread'] ) );
		}
		return array( 'unreferenced', __( 'Checked: post content, post meta, options and widgets.', 'performant-unused-media' ) );
	}

	/**
	 * Remember the first value that could not be read.
	 *
	 * @param array<string,mixed> $data Job data.
	 * @param string              $what What it was.
	 */
	private function note_unread( array &$data, string $what ): void {
		if ( empty( $data['unread'] ) ) {
			$data['unread'] = $what;
		}
	}

	/**
	 * Throw the database's error so the job stops "failed" with the cause.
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
