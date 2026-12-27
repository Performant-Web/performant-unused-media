<?php
/**
 * Data access for scan results and evidence (SPEC §9 component 9).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Results;

use Performant\UnusedMedia\Hold\Holder;
use Performant\UnusedMedia\Lifecycle;

/**
 * Reads and writes perfum_results and perfum_evidence. Callers check capabilities.
 * Writes throw RuntimeException on a database error; reads return empty values.
 */
final class Store {

	const USED      = 'used';
	const UNUSED    = 'unused';
	const CANT_TELL = 'cant_tell';

	const MAX_EVIDENCE = 20;

	const LABEL_LENGTH = 191;

	/**
	 * Write a scan's files as Can't tell / incomplete. Existing rows are left alone.
	 *
	 * @param int                                       $scan_id Scan.
	 * @param array<int, array{media_id:int, size:int}> $rows    Files.
	 * @throws \RuntimeException On a database error.
	 */
	public function insert_rows( int $scan_id, array $rows ): void {
		global $wpdb;
		if ( ! $rows ) {
			return;
		}
		$values = array();
		foreach ( $rows as $row ) {
			$values[] = $wpdb->prepare( '(%d, %d, %s, %d, %s)', $scan_id, $row['media_id'], self::CANT_TELL, $row['size'], 'incomplete' );
		}
		$table = Lifecycle::table( 'results' );
		$this->write( 'INSERT IGNORE INTO ' . $table . ' (scan_id, media_id, state, size, cause) VALUES ' . implode( ', ', $values ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Record the places a file is used, at most 20 rows per file, plus a count.
	 *
	 * @param int                                                                       $scan_id Scan.
	 * @param array<int, array{media_id:int, type:string, source_id:int, label:string}> $refs    References.
	 * @throws \RuntimeException On a database error.
	 */
	public function add_evidence( int $scan_id, array $refs ): void {
		global $wpdb;
		if ( ! $refs ) {
			return;
		}
		$ids          = array_values( array_unique( array_map( 'intval', array_column( $refs, 'media_id' ) ) ) );
		$results      = Lifecycle::table( 'results' );
		$evidence     = Lifecycle::table( 'evidence' );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$counts       = $this->read_col_pairs( $wpdb->prepare( "SELECT media_id, evidence_count FROM {$results} WHERE scan_id = %d AND media_id IN ({$placeholders})", array_merge( array( $scan_id ), $ids ) ) ); // phpcs:ignore WordPress.DB
		$added        = array();
		$values       = array();
		foreach ( $refs as $ref ) {
			$id = (int) $ref['media_id'];
			if ( ! isset( $counts[ $id ] ) ) {
				continue;
			}
			++$counts[ $id ];
			$added[ $id ] = ( $added[ $id ] ?? 0 ) + 1;
			if ( $counts[ $id ] <= self::MAX_EVIDENCE ) {
				$values[] = $wpdb->prepare( '(%d, %d, %s, %d, %s)', $scan_id, $id, $ref['type'], $ref['source_id'], mb_substr( (string) $ref['label'], 0, self::LABEL_LENGTH ) );
			}
		}
		if ( $values ) {
			$this->write( "INSERT INTO {$evidence} (scan_id, media_id, source_type, source_id, label) VALUES " . implode( ', ', $values ) ); // phpcs:ignore WordPress.DB
		}
		foreach ( $added as $id => $n ) {
			$this->write( $wpdb->prepare( "UPDATE {$results} SET evidence_count = evidence_count + %d WHERE scan_id = %d AND media_id = %d", $n, $scan_id, $id ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Set state and cause, one UPDATE per distinct pair.
	 *
	 * @param int                                           $scan_id Scan.
	 * @param array<int, array{state:string, cause:string}> $states  By media ID.
	 * @throws \RuntimeException On a database error.
	 */
	public function set_states( int $scan_id, array $states ): void {
		global $wpdb;
		$groups = array();
		foreach ( $states as $media_id => $s ) {
			$groups[ $s['state'] . "\0" . $s['cause'] ][] = (int) $media_id;
		}
		$table = Lifecycle::table( 'results' );
		foreach ( $groups as $key => $ids ) {
			list( $state, $cause ) = explode( "\0", $key, 2 );
			$in                    = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$this->write( $wpdb->prepare( "UPDATE {$table} SET state = %s, cause = %s WHERE scan_id = %d AND media_id IN ({$in})", array_merge( array( $state, $cause, $scan_id ), $ids ) ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Delete up to $limit rows of each table that belong to scans not kept.
	 *
	 * @param int[] $keep_scan_ids Scans to keep.
	 * @param int   $limit         Rows per table.
	 * @return int Rows deleted.
	 * @throws \RuntimeException On a database error.
	 */
	public function purge( array $keep_scan_ids, int $limit = 5000 ): int {
		global $wpdb;
		$keep    = array_map( 'intval', $keep_scan_ids );
		$where   = $keep ? $wpdb->prepare( 'scan_id NOT IN (' . implode( ', ', array_fill( 0, count( $keep ), '%d' ) ) . ')', $keep ) : '1=1'; // phpcs:ignore WordPress.DB
		$deleted = 0;
		foreach ( array( 'results', 'evidence' ) as $short ) {
			$deleted += $this->write( 'DELETE FROM ' . Lifecycle::table( $short ) . " WHERE {$where} LIMIT " . max( 1, $limit ) ); // phpcs:ignore WordPress.DB
		}
		return $deleted;
	}

	/**
	 * Files per state.
	 *
	 * @param int $scan_id Scan.
	 * @return array{all:int, used:int, unused:int, cant_tell:int}
	 */
	public function counts( int $scan_id ): array {
		global $wpdb;
		$out   = array(
			'all'       => 0,
			'used'      => 0,
			'unused'    => 0,
			'cant_tell' => 0,
		);
		$table = Lifecycle::table( 'results' );
		foreach ( $this->read_col_pairs( $wpdb->prepare( "SELECT state, COUNT(*) FROM {$table} WHERE scan_id = %d GROUP BY state", $scan_id ) ) as $state => $n ) { // phpcs:ignore WordPress.DB
			if ( isset( $out[ $state ] ) ) {
				$out[ $state ] = (int) $n;
				$out['all']   += (int) $n;
			}
		}
		return $out;
	}

	/**
	 * Evidence counts for many files in one query; files with no row are absent.
	 *
	 * @param int   $scan_id   Scan.
	 * @param int[] $media_ids Files.
	 * @return array<int,int>
	 */
	public function evidence_counts( int $scan_id, array $media_ids ): array {
		global $wpdb;
		$ids = array_map( 'intval', $media_ids );
		if ( ! $ids ) {
			return array();
		}
		$table = Lifecycle::table( 'results' );
		$in    = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$pairs = $this->read_col_pairs( $wpdb->prepare( "SELECT media_id, evidence_count FROM {$table} WHERE scan_id = %d AND media_id IN ({$in})", array_merge( array( $scan_id ), $ids ) ) ); // phpcs:ignore WordPress.DB
		$out   = array();
		foreach ( $pairs as $id => $n ) {
			$out[ (int) $id ] = (int) $n;
		}
		return $out;
	}

	/**
	 * Total size of Unused files.
	 *
	 * @param int $scan_id Scan.
	 */
	public function unused_bytes( int $scan_id ): int {
		global $wpdb;
		$table = Lifecycle::table( 'results' );
		$wpdb->suppress_errors( true );
		$sum = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(size) FROM {$table} WHERE scan_id = %d AND state = %s", $scan_id, self::UNUSED ) ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( false );
		return (int) $sum;
	}

	/**
	 * One page of rows. Only size and media_id sort; ties break on media_id ascending.
	 *
	 * @param int         $scan_id  Scan.
	 * @param string|null $state    State or null for all.
	 * @param string      $orderby  size or media_id.
	 * @param string      $order    asc or desc.
	 * @param int         $page     1-based.
	 * @param int         $per_page Rows per page.
	 * @return array<int, array{media_id:int, state:string, size:int, cause:string, evidence_count:int}>
	 */
	public function page( int $scan_id, ?string $state, string $orderby = 'size', string $order = 'desc', int $page = 1, int $per_page = 50 ): array {
		global $wpdb;
		$table    = Lifecycle::table( 'results' );
		$orderby  = 'media_id' === $orderby ? 'media_id' : 'size';
		$dir      = 'asc' === strtolower( $order ) ? 'ASC' : 'DESC';
		$per_page = max( 1, $per_page );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		$tie      = 'size' === $orderby ? ', media_id ASC' : '';
		$sql      = "SELECT media_id, state, size, cause, evidence_count FROM {$table} WHERE scan_id = %d";
		$args     = array( $scan_id );
		if ( null !== $state ) {
			$sql   .= ' AND state = %s';
			$args[] = $state;
		}
		$sql   .= " ORDER BY {$orderby} {$dir}{$tie} LIMIT %d OFFSET %d";
		$args[] = $per_page;
		$args[] = $offset;
		$wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( false );
		return array_map( array( $this, 'cast_row' ), $rows ? $rows : array() );
	}

	/**
	 * Rows of the scan whose media is held, oldest hold first, then media ID.
	 *
	 * @param int $scan_id  Scan.
	 * @param int $page     1-based.
	 * @param int $per_page Rows per page.
	 * @return array<int, array{media_id:int, state:string, size:int, cause:string, evidence_count:int}>
	 */
	public function held_page( int $scan_id, int $page, int $per_page ): array {
		global $wpdb;
		$table    = Lifecycle::table( 'results' );
		$per_page = max( 1, $per_page );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		$wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT r.media_id, r.state, r.size, r.cause, r.evidence_count FROM {$table} r INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = r.media_id AND pm.meta_key = %s WHERE r.scan_id = %d ORDER BY CAST(pm.meta_value AS UNSIGNED) ASC, r.media_id ASC LIMIT %d OFFSET %d", Holder::META, $scan_id, $per_page, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( false );
		return array_map( array( $this, 'cast_row' ), $rows ? $rows : array() );
	}

	/**
	 * How many files of the scan are held.
	 *
	 * @param int $scan_id Scan.
	 */
	public function held_count( int $scan_id ): int {
		global $wpdb;
		$table = Lifecycle::table( 'results' );
		$wpdb->suppress_errors( true );
		$n = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} r INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = r.media_id AND pm.meta_key = %s WHERE r.scan_id = %d", Holder::META, $scan_id ) ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( false );
		return (int) $n;
	}

	/**
	 * Held files the scan found Used, by media ID ascending.
	 *
	 * @param int $scan_id Scan.
	 * @param int $limit   Most to return.
	 * @return int[]
	 */
	public function used_held( int $scan_id, int $limit ): array {
		global $wpdb;
		$table = Lifecycle::table( 'results' );
		$wpdb->suppress_errors( true );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT r.media_id FROM {$table} r INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = r.media_id AND pm.meta_key = %s WHERE r.scan_id = %d AND r.state = %s ORDER BY r.media_id ASC LIMIT %d", Holder::META, $scan_id, self::USED, max( 1, $limit ) ) ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( false );
		return array_map( 'intval', $ids ? $ids : array() );
	}

	/**
	 * One file's row.
	 *
	 * @param int $scan_id  Scan.
	 * @param int $media_id File.
	 * @return array{media_id:int, state:string, size:int, cause:string, evidence_count:int}|null
	 */
	public function get( int $scan_id, int $media_id ): ?array {
		global $wpdb;
		$table = Lifecycle::table( 'results' );
		$wpdb->suppress_errors( true );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT media_id, state, size, cause, evidence_count FROM {$table} WHERE scan_id = %d AND media_id = %d", $scan_id, $media_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( false );
		return $row ? $this->cast_row( $row ) : null;
	}

	/**
	 * Places for many files in one query, in the order found.
	 *
	 * @param int   $scan_id   Scan.
	 * @param int[] $media_ids Files.
	 * @return array<int, list<array{type:string, source_id:int, label:string}>>
	 */
	public function places( int $scan_id, array $media_ids ): array {
		global $wpdb;
		$ids = array_map( 'intval', $media_ids );
		if ( ! $ids ) {
			return array();
		}
		$table = Lifecycle::table( 'evidence' );
		$in    = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT media_id, source_type, source_id, label FROM {$table} WHERE scan_id = %d AND media_id IN ({$in}) ORDER BY id ASC", array_merge( array( $scan_id ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( false );
		$out = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ (int) $row['media_id'] ][] = array(
				'type'      => $row['source_type'],
				'source_id' => (int) $row['source_id'],
				'label'     => $row['label'],
			);
		}
		return $out;
	}

	/**
	 * Run a write; throw with the database error on failure.
	 *
	 * @param string $sql Prepared SQL.
	 * @return int Rows affected.
	 * @throws \RuntimeException On a database error.
	 */
	private function write( string $sql ): int {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$result = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( false );
		if ( false === $result ) {
			throw new \RuntimeException( $wpdb->last_error ? $wpdb->last_error : 'Database error' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		return (int) $result;
	}

	/**
	 * Run a two-column read into key => value; empty on error.
	 *
	 * @param string $sql Prepared SQL.
	 * @return array<int|string, int|string>
	 */
	private function read_col_pairs( string $sql ): array {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $sql, ARRAY_N ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( false );
		$out = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$out[ is_numeric( $row[0] ) ? (int) $row[0] : $row[0] ] = (int) $row[1];
		}
		return $out;
	}

	/**
	 * Cast a database row to its types.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array{media_id:int, state:string, size:int, cause:string, evidence_count:int}
	 */
	private function cast_row( array $row ): array {
		return array(
			'media_id'       => (int) $row['media_id'],
			'state'          => (string) $row['state'],
			'size'           => (int) $row['size'],
			'cause'          => (string) $row['cause'],
			'evidence_count' => (int) $row['evidence_count'],
		);
	}
}
