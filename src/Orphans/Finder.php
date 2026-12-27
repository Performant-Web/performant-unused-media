<?php
/**
 * Lists the files in the uploads year/month folders that no media entry owns (SPEC §9 component 15, F9).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Orphans;

use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Lifecycle;
use WP_Error;

/**
 * Reads directory listings, names, sizes and dates, and nothing else: no file is opened, moved or changed
 * (SPEC §7, Must never 5 and 6). Rows start as "cant_tell"; References gives each its state after the listing.
 * Not final: a test subclass replaces read_folder(), because root ignores chmod 000 (SPEC F9 criterion 6).
 */
class Finder {

	public const JOB = 'orphans';

	private const PURGE_BATCH  = 5000;
	private const KEEP_FOLDERS = 20;
	private const INSERT_CHUNK = 200;

	/**
	 * Directory entries read per step.
	 *
	 * @var int
	 */
	private int $limit;

	/**
	 * The references phases; built on the first step that needs it.
	 *
	 * @var References|null
	 */
	private ?References $references;

	/**
	 * Set the batch limit.
	 *
	 * @param int             $limit      Entries per step (SPEC §10: 2,000).
	 * @param References|null $references Reader of the references phases (default limits).
	 */
	public function __construct( int $limit = 2000, ?References $references = null ) {
		$this->limit      = max( 1, $limit );
		$this->references = $references;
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
	 * Start a listing: writes its data and schedules the first step; reads no folder.
	 *
	 * @return true|WP_Error
	 */
	public function start() {
		$data    = Jobs::data( self::JOB );
		$started = Jobs::start( self::JOB );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		Jobs::set_data(
			self::JOB,
			array(
				'scan_id'          => max( time(), 1 + (int) ( $data['scan_id'] ?? 0 ) ),
				'phase'            => 'list',
				'unreadable'       => array(),
				'unreadable_count' => 0,
			)
		);
		return true;
	}

	/**
	 * Stop after the current step.
	 */
	public function cancel(): bool {
		return Jobs::cancel( self::JOB );
	}

	/**
	 * Continue a failed listing from its saved cursor.
	 */
	public function resume(): bool {
		return Jobs::resume( self::JOB );
	}

	/**
	 * Where the listing is.
	 *
	 * @return array<string,mixed>
	 */
	public function status(): array {
		$job  = Jobs::status( self::JOB );
		$data = $job['data'];
		return array(
			'state'            => $job['state'],
			'error'            => $job['error'],
			'phase'            => (string) ( $data['phase'] ?? '' ),
			'done'             => $job['done'],
			'total'            => $job['total'],
			'unreadable'       => $data['unreadable'] ?? array(),
			'unreadable_count' => (int) ( $data['unreadable_count'] ?? 0 ),
			'scan_id'          => (int) ( $data['scan_id'] ?? 0 ),
			'finished'         => 'done' === $job['state'],
		);
	}

	/**
	 * One batch: purge the rows of earlier listings, then list folder after folder.
	 *
	 * @param mixed               $cursor   Null at the start, then { folder, after }.
	 * @param array<mixed>        $args     Unused.
	 * @param float               $deadline Time the step must end by.
	 * @param array<string,mixed> $data     The job's data.
	 * @return array<string,mixed>
	 */
	public function step( $cursor, array $args, float $deadline, array $data ): array {
		unset( $args );
		$scan_id = (int) ( $data['scan_id'] ?? 0 );
		$phase   = (string) ( $data['phase'] ?? 'list' );
		if ( 'list' !== $phase ) {
			$this->references = $this->references ?? new References();
			return $this->references->step( $phase, (int) $cursor, $deadline, $data );
		}
		if ( ! is_array( $cursor ) ) {
			$purged = $this->purge( $scan_id );
			return array(
				'cursor' => $purged ? array(
					'folder' => '',
					'after'  => '',
				) : null,
				'data'   => $data,
			);
		}
		// A step that failed may have written rows past the saved cursor; they are listed again.
		$this->forget_after( $scan_id, $cursor['folder'] . '/' . $cursor['after'] );

		$left    = $this->limit;
		$rows    = array();
		$folders = $this->folders();
		$cursor  = $this->walk( $folders, $cursor, $deadline, $left, $rows, $data );
		$this->insert( $scan_id, $rows );
		/**
		 * Fires after a step stored its rows.
		 *
		 * @param int $count Rows stored by the step.
		 */
		do_action( 'perfum_orphans_step', count( $rows ) );

		$listed = null === $cursor;
		if ( $listed ) {
			$data['phase'] = 'refs_content';
		}
		return array(
			'cursor' => $listed ? 0 : $cursor,
			'done'   => $this->limit - $left,
			'data'   => $data,
		);
	}

	/**
	 * List folders from the cursor until the entry or time limit; returns the next cursor, or null at the end.
	 *
	 * @param string[]                                            $folders  Sorted folder paths relative to uploads.
	 * @param array<string,mixed>                                 $cursor   { folder, after }.
	 * @param float                                               $deadline End time.
	 * @param int                                                 $left     Entries still allowed (updated).
	 * @param array<int,array{path:string,size:int,modified:int}> $rows     Collected rows (updated).
	 * @param array<string,mixed>                                 $data     Job data (unreadable folders are added).
	 * @return array<string,string>|null
	 */
	private function walk( array $folders, array $cursor, float $deadline, int &$left, array &$rows, array &$data ): ?array {
		$base = wp_get_upload_dir()['basedir'];
		foreach ( $folders as $folder ) {
			if ( strcmp( $folder, $cursor['folder'] ) < 0 ) {
				continue;
			}
			$after = $folder === $cursor['folder'] ? $cursor['after'] : '';
			$names = $this->read_folder( $base . '/' . $folder );
			if ( false === $names ) {
				$this->note_unreadable( $data, $folder );
				continue;
			}
			$names = array_values( array_filter( $names, static fn( $n ) => strcmp( $n, $after ) > 0 ) );
			sort( $names, SORT_STRING );
			$owned = $this->owned( $folder );
			foreach ( $names as $name ) {
				if ( $left <= 0 || microtime( true ) >= $deadline ) {
					return array(
						'folder' => $folder,
						'after'  => $after,
					);
				}
				--$left;
				$after = $name;
				$row   = $this->row( $base, $folder, $name, $owned );
				if ( $row ) {
					$rows[] = $row;
				}
			}
		}
		return null;
	}

	/**
	 * Names in one folder, or false when it cannot be read. The only place a folder is listed.
	 *
	 * @param string $path Absolute folder path.
	 * @return string[]|false
	 */
	protected function read_folder( string $path ) {
		return is_readable( $path ) ? scandir( $path ) : false;
	}

	/**
	 * One row for a plain, unowned file, or null.
	 *
	 * @param string             $base   Uploads base directory.
	 * @param string             $folder YYYY/MM.
	 * @param string             $name   File name.
	 * @param array<string,true> $owned  File names that media entries own.
	 * @return array{path:string,size:int,modified:int}|null
	 */
	private function row( string $base, string $folder, string $name, array $owned ): ?array {
		$full = $base . '/' . $folder . '/' . $name;
		if ( '.' === $name[0] || isset( $owned[ $name ] ) || is_link( $full ) || ! is_file( $full ) ) {
			return null;
		}
		return array(
			'path'     => $folder . '/' . $name,
			'size'     => (int) filesize( $full ),
			'modified' => (int) filemtime( $full ),
		);
	}

	/**
	 * The year/month folders to read, in byte order, minus ignored ones and symlinks.
	 *
	 * @return string[]
	 */
	private function folders(): array {
		$base    = wp_get_upload_dir()['basedir'];
		$ignored = array_map( static fn( $p ) => trim( (string) $p, '/' ), (array) apply_filters( 'perfum_orphan_ignored_folders', array() ) );
		$out     = array();
		foreach ( $this->subfolders( $base, '/^\d{4}$/' ) as $year ) {
			foreach ( $this->subfolders( $base . '/' . $year, '/^\d{2}$/' ) as $month ) {
				$path = $year . '/' . $month;
				if ( ! $this->is_ignored( $path, $ignored ) ) {
					$out[] = $path;
				}
			}
		}
		return $out;
	}

	/**
	 * Names of real (not linked) folders whose name matches.
	 *
	 * @param string $dir     Directory.
	 * @param string $pattern Regex for the name.
	 * @return string[]
	 */
	private function subfolders( string $dir, string $pattern ): array {
		$names = is_readable( $dir ) ? scandir( $dir ) : false;
		if ( false === $names ) {
			return array();
		}
		$names = array_filter( $names, static fn( $n ) => 1 === preg_match( $pattern, $n ) && is_dir( $dir . '/' . $n ) && ! is_link( $dir . '/' . $n ) );
		$names = array_values( $names );
		sort( $names, SORT_STRING );
		return $names;
	}

	/**
	 * Whether a folder is, or is inside, an ignored one.
	 *
	 * @param string   $path    YYYY/MM.
	 * @param string[] $ignored Ignored paths.
	 */
	private function is_ignored( string $path, array $ignored ): bool {
		foreach ( $ignored as $prefix ) {
			if ( '' !== $prefix && ( $path === $prefix || 0 === strpos( $path, $prefix . '/' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * File names owned by media entries in a folder: the file, its sizes, the original and backup sizes.
	 *
	 * @param string $folder YYYY/MM.
	 * @return array<string,true>
	 */
	private function owned( string $folder ): array {
		global $wpdb;
		$like  = $wpdb->esc_like( $folder . '/' ) . '%';
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.meta_value AS file, m.meta_value AS meta, b.meta_value AS backup FROM {$wpdb->postmeta} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.post_id AND m.meta_key = '_wp_attachment_metadata'
				LEFT JOIN {$wpdb->postmeta} b ON b.post_id = p.post_id AND b.meta_key = '_wp_attachment_backup_sizes'
				WHERE p.meta_key = '_wp_attached_file' AND p.meta_value LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL
				$like
			)
		);
		$names = array();
		foreach ( (array) $rows as $r ) {
			$meta    = maybe_unserialize( (string) $r->meta );
			$backup  = maybe_unserialize( (string) $r->backup );
			$names[] = (string) $r->file;
			if ( is_array( $meta ) ) {
				$names[] = (string) ( $meta['file'] ?? '' );
				$names[] = (string) ( $meta['original_image'] ?? '' );
				$names   = array_merge( $names, $this->size_files( $meta['sizes'] ?? array() ) );
			}
			$names = array_merge( $names, $this->size_files( $backup ) );
		}
		$map = array();
		foreach ( $names as $n ) {
			if ( '' !== $n ) {
				$map[ basename( $n ) ] = true;
			}
		}
		return $map;
	}

	/**
	 * File names in a sizes array, including other formats of a size.
	 *
	 * @param mixed $sizes Size => details.
	 * @return string[]
	 */
	private function size_files( $sizes ): array {
		$out = array();
		foreach ( is_array( $sizes ) ? $sizes : array() as $size ) {
			if ( ! is_array( $size ) ) {
				continue;
			}
			$out[] = (string) ( $size['file'] ?? '' );
			foreach ( is_array( $size['sources'] ?? null ) ? $size['sources'] : array() as $source ) {
				$out[] = is_array( $source ) ? (string) ( $source['file'] ?? '' ) : '';
			}
		}
		return $out;
	}

	/**
	 * Remember an unreadable folder: twenty are kept, all are counted.
	 *
	 * @param array<string,mixed> $data   Job data.
	 * @param string              $folder Folder path.
	 */
	private function note_unreadable( array &$data, string $folder ): void {
		if ( in_array( $folder, $data['unreadable'], true ) ) {
			return;
		}
		++$data['unreadable_count'];
		if ( count( $data['unreadable'] ) < self::KEEP_FOLDERS ) {
			$data['unreadable'][] = $folder;
		}
	}

	/**
	 * Delete up to one batch of rows from other listings.
	 *
	 * @param int $scan_id This listing.
	 * @return bool Whether nothing is left to delete.
	 */
	private function purge( int $scan_id ): bool {
		global $wpdb;
		$table = Lifecycle::table( 'orphans' );
		$n     = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE scan_id <> %d LIMIT %d", $scan_id, self::PURGE_BATCH ) ); // phpcs:ignore WordPress.DB
		return (int) $n < self::PURGE_BATCH;
	}

	/**
	 * Delete this listing's rows whose path sorts after a path (byte order).
	 *
	 * @param int    $scan_id This listing.
	 * @param string $path    Folder and last file name.
	 */
	private function forget_after( int $scan_id, string $path ): void {
		global $wpdb;
		$table = Lifecycle::table( 'orphans' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE scan_id = %d AND path > %s", $scan_id, $path ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Store rows as "can't tell" until the references phase decides.
	 *
	 * @param int                                                 $scan_id This listing.
	 * @param array<int,array{path:string,size:int,modified:int}> $rows    Path, size, modified.
	 */
	private function insert( int $scan_id, array $rows ): void {
		global $wpdb;
		$table = Lifecycle::table( 'orphans' );
		$cause = __( 'Not checked against the sources yet.', 'performant-unused-media' );
		foreach ( array_chunk( $rows, self::INSERT_CHUNK ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $r ) {
				$values[] = $wpdb->prepare( "(%d, %s, %d, %s, 'cant_tell', %s, '[]', 0)", $scan_id, $r['path'], $r['size'], gmdate( 'Y-m-d H:i:s', $r['modified'] ), $cause );
			}
			$wpdb->query( "INSERT INTO {$table} (scan_id, path, size, modified, state, cause, places, places_count) VALUES " . implode( ', ', $values ) ); // phpcs:ignore WordPress.DB
		}
	}
}
