<?php
/**
 * Permanent delete of files held long enough, with a re-check, a record and a CSV (SPEC §9 component 11, F6).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Hold;

use Performant\UnusedMedia\Api;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Planner;

/**
 * The only class that deletes files, and only through wp_delete_attachment(). Every doubt keeps the file.
 * Not final: the tests override writable() in a subclass, since chmod means nothing when tests run as root.
 */
class Deleter {

	public const BATCH          = 20;
	public const RETAIN_DAYS    = 90;
	public const RETAIN_ROWS    = 10000;
	public const PRIVACY_PAGE   = 500;
	private const MIN_HOLD_DAYS = 30;

	/**
	 * Re-checker.
	 *
	 * @var Holder
	 */
	private Holder $holder;

	/**
	 * Results store, for the size from the last scan.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Planner, for the last scan.
	 *
	 * @var Planner
	 */
	private Planner $planner;

	/**
	 * Keep the parts.
	 *
	 * @param Holder  $holder  Holder.
	 * @param Store   $store   Store.
	 * @param Planner $planner Planner.
	 */
	public function __construct( Holder $holder, Store $store, Planner $planner ) {
		$this->holder  = $holder;
		$this->store   = $store;
		$this->planner = $planner;
	}

	/**
	 * Days a file must be held before it can be deleted; never below 30 in v0.1.
	 */
	public static function hold_days(): int {
		/**
		 * Filters the days a file is held before delete is offered. Values below 30 are ignored.
		 *
		 * @param int $days Default 30.
		 */
		return max( self::MIN_HOLD_DAYS, (int) apply_filters( 'perfum_hold_days', self::MIN_HOLD_DAYS ) );
	}

	/**
	 * Which of up to 20 files could be deleted now. Changes nothing.
	 *
	 * @param int[] $ids Media IDs.
	 * @return array{deletable:array<int,array{id:int,title:string,file:string,size:int}>, left_out:array<int,array{id:int,title:string,reason:string}>}
	 */
	public function check( array $ids ): array {
		$deletable = array();
		$left_out  = array();
		foreach ( $this->evaluate( $this->clean( array_slice( $ids, 0, self::BATCH ) ) ) as $id => $reason ) {
			if ( '' === $reason ) {
				$deletable[] = array(
					'id'    => $id,
					'title' => wp_strip_all_tags( get_the_title( $id ) ),
					'file'  => wp_basename( (string) get_post_meta( $id, '_wp_attached_file', true ) ),
					'size'  => $this->size( $id ),
				);
			} else {
				$left_out[] = $this->entry( $id, $reason );
			}
		}
		return array(
			'deletable' => $deletable,
			'left_out'  => $left_out,
		);
	}

	/**
	 * Delete one batch (ids[offset … offset+19]) after checking each file again.
	 *
	 * @param int[] $ids    The confirmed list.
	 * @param int   $offset Where this batch starts.
	 * @return array<string,mixed> deleted, skipped, next, deleted_bytes and maybe error.
	 */
	public function delete( array $ids, int $offset ): array {
		$ids     = $this->clean( $ids );
		$batch   = array_slice( $ids, max( 0, $offset ), self::BATCH );
		$out     = array(
			'deleted'       => array(),
			'skipped'       => array(),
			'next'          => null,
			'deleted_bytes' => 0,
		);
		$reasons = $this->evaluate( $batch );
		foreach ( $batch as $i => $id ) {
			if ( '' !== $reasons[ $id ] ) {
				$out['skipped'][] = $this->entry( $id, $reasons[ $id ] );
				continue;
			}
			$record = $this->record( $id );
			$error  = $this->remove( $id, $record );
			if ( '' !== $error ) {
				$out['error'] = array(
					'id'      => $id,
					'message' => $error,
				);
				$out['next']  = $offset + $i;
				$this->prune();
				return $out;
			}
			$out['deleted'][]      = array(
				'id'   => $id,
				'file' => $record['file_name'],
				'size' => $record['size'],
			);
			$out['deleted_bytes'] += $record['size'];
		}
		$out['next'] = $offset + self::BATCH < count( $ids ) ? $offset + self::BATCH : null;
		$this->prune();
		return $out;
	}

	/**
	 * Drop record rows older than 90 days, then the oldest beyond 10,000.
	 */
	public function prune(): void {
		global $wpdb;
		$table = Lifecycle::table( 'deleted' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE deleted_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::RETAIN_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		$edge = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", self::RETAIN_ROWS ) ); // phpcs:ignore WordPress.DB
		if ( $edge ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", (int) $edge ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Whether the record keeps any row (the Held tab offers its CSV then).
	 */
	public static function has_record(): bool {
		global $wpdb;
		$table = Lifecycle::table( 'deleted' );
		return (bool) $wpdb->get_var( "SELECT id FROM {$table} LIMIT 1" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * The CSV of deleted files, formula characters neutralised.
	 *
	 * @param int $since Unix time; 0 for every kept row.
	 */
	public function csv( int $since = 0 ): string {
		global $wpdb;
		$this->prune();
		$table = Lifecycle::table( 'deleted' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT media_id, file_name, size, held_at, deleted_at, user_id FROM {$table} WHERE deleted_at >= %s ORDER BY deleted_at ASC, id ASC", gmdate( 'Y-m-d H:i:s', $since ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$lines = array( $this->line( array( 'ID', 'File name', 'Size (bytes)', 'Held date', 'Deleted date', 'User' ) ) );
		foreach ( $rows as $row ) {
			$lines[] = $this->line(
				array(
					(string) $row['media_id'],
					(string) $row['file_name'],
					(string) $row['size'],
					$this->local( (string) $row['held_at'] ),
					$this->local( (string) $row['deleted_at'] ),
					$this->user( (int) $row['user_id'] ),
				)
			);
		}
		return implode( '', $lines );
	}

	/**
	 * Personal-data exporter: the record rows of the user with this email, 500 per page (SPEC §13).
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public function export( string $email, int $page = 1 ): array {
		global $wpdb;
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$table = Lifecycle::table( 'deleted' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, file_name, size, held_at, deleted_at FROM {$table} WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d", $user->ID, self::PRIVACY_PAGE, ( max( 1, $page ) - 1 ) * self::PRIVACY_PAGE ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$data  = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id'    => 'perfum-deleted',
				'group_label' => __( 'Media files you deleted', 'performant-unused-media' ),
				'item_id'     => 'perfum-deleted-' . (int) $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'File name', 'performant-unused-media' ),
						'value' => (string) $row['file_name'],
					),
					array(
						'name'  => __( 'Size', 'performant-unused-media' ),
						'value' => (string) size_format( (int) $row['size'] ),
					),
					array(
						'name'  => __( 'Held date', 'performant-unused-media' ),
						'value' => $this->local( (string) $row['held_at'] ),
					),
					array(
						'name'  => __( 'Deleted date', 'performant-unused-media' ),
						'value' => $this->local( (string) $row['deleted_at'] ),
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PRIVACY_PAGE,
		);
	}

	/**
	 * Personal-data eraser: anonymises the user's record rows (user ID to 0), 500 per call, and keeps
	 * the file names and dates so the site keeps its record of what was deleted (provisional, #37).
	 * Anonymised rows leave the match, so every call takes the next 500 and $page is not needed.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1 (unused).
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public function erase( string $email, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		global $wpdb;
		$user    = get_user_by( 'email', $email );
		$changed = 0;
		if ( $user ) {
			$table   = Lifecycle::table( 'deleted' );
			$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET user_id = 0 WHERE user_id = %d ORDER BY id ASC LIMIT %d", $user->ID, self::PRIVACY_PAGE ) ); // phpcs:ignore WordPress.DB
		}
		return array(
			'items_removed'  => $changed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => $changed < self::PRIVACY_PAGE,
		);
	}

	/**
	 * Why each file may not be deleted now ('' when it may). Re-checks the rest against the site.
	 *
	 * @param int[] $ids At most 20 IDs.
	 * @return array<int,string>
	 */
	private function evaluate( array $ids ): array {
		$reasons = array();
		$open    = array();
		$days    = self::hold_days();
		foreach ( $ids as $id ) {
			$held = (int) get_post_meta( $id, Holder::META, true );
			if ( ! $held ) {
				$reasons[ $id ] = __( 'Not held', 'performant-unused-media' );
			} elseif ( $held + $days * DAY_IN_SECONDS > time() ) {
				/* translators: 1: days held so far, 2: days needed. */
				$reasons[ $id ] = sprintf( __( 'Held %1$d days; delete is offered after %2$d', 'performant-unused-media' ), (int) floor( ( time() - $held ) / DAY_IN_SECONDS ), $days );
			} elseif ( ! current_user_can( 'delete_post', $id ) ) {
				$reasons[ $id ] = __( "You can't delete this file", 'performant-unused-media' );
			} else {
				$open[] = $id;
			}
		}
		foreach ( $open ? $this->holder->recheck( $open ) : array() as $id => $now ) {
			if ( Store::UNUSED === $now['state'] && ! $this->writable( dirname( (string) get_attached_file( $id ) ) ) ) {
				// wp_delete_attachment() would drop the entry and leave the file, which we could then never touch.
				$reasons[ $id ] = __( 'The uploads folder is not writable, so this file was kept.', 'performant-unused-media' );
			} elseif ( Store::UNUSED === $now['state'] ) {
				$reasons[ $id ] = '';
			} elseif ( Store::USED === $now['state'] ) {
				/* translators: %s: where the file is used. */
				$reasons[ $id ] = sprintf( __( 'Now in use: %s', 'performant-unused-media' ), $now['place'] );
			} elseif ( Store::CANT_TELL === $now['state'] ) {
				/* translators: %s: why the file cannot be judged. */
				$reasons[ $id ] = sprintf( __( "Can't tell now: %s", 'performant-unused-media' ), Api::cause_text( $now['cause'] ) );
			} else {
				$reasons[ $id ] = __( 'File not found', 'performant-unused-media' );
			}
		}
		$ordered = array();
		foreach ( $ids as $id ) {
			$ordered[ $id ] = $reasons[ $id ];
		}
		return $ordered;
	}

	/**
	 * Whether files in this folder can be removed.
	 *
	 * @param string $dir Folder of the attached file.
	 */
	protected function writable( string $dir ): bool {
		return wp_is_writable( $dir );
	}

	/**
	 * What the record keeps about a file, read before it is deleted.
	 *
	 * @param int $id Media ID.
	 * @return array{file_name:string,size:int,held_at:int}
	 */
	private function record( int $id ): array {
		return array(
			'file_name' => wp_basename( (string) get_post_meta( $id, '_wp_attached_file', true ) ),
			'size'      => $this->size( $id ),
			'held_at'   => (int) get_post_meta( $id, Holder::META, true ),
		);
	}

	/**
	 * Delete the attachment, then write the record. Returns '' on success, else the message.
	 *
	 * @param int                                          $id     Media ID.
	 * @param array{file_name:string,size:int,held_at:int} $record Record.
	 */
	private function remove( int $id, array $record ): string {
		global $wpdb;
		try {
			$gone = wp_delete_attachment( $id, true );
		} catch ( \Throwable $e ) {
			return $e->getMessage();
		}
		if ( ! $gone ) {
			return __( 'WordPress could not delete this file.', 'performant-unused-media' );
		}
		$wpdb->suppress_errors( true );
		$done = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table( 'deleted' ),
			array(
				'media_id'   => $id,
				'file_name'  => $record['file_name'],
				'size'       => $record['size'],
				'held_at'    => gmdate( 'Y-m-d H:i:s', $record['held_at'] ),
				'deleted_at' => gmdate( 'Y-m-d H:i:s' ),
				'user_id'    => get_current_user_id(),
			),
			array( '%d', '%s', '%d', '%s', '%s', '%d' )
		);
		$wpdb->suppress_errors( false );
		return false === $done ? __( 'The file was deleted but the record could not be written.', 'performant-unused-media' ) : '';
	}

	/**
	 * Size from the last scan, 0 if unknown.
	 *
	 * @param int $id Media ID.
	 */
	private function size( int $id ): int {
		$last = $this->planner->last();
		$row  = $last ? $this->store->get( (int) $last['id'], $id ) : null;
		return $row ? $row['size'] : 0;
	}

	/**
	 * One skipped or left-out entry.
	 *
	 * @param int    $id     Media ID.
	 * @param string $reason Reason.
	 * @return array{id:int,title:string,reason:string}
	 */
	private function entry( int $id, string $reason ): array {
		return array(
			'id'     => $id,
			'title'  => wp_strip_all_tags( get_the_title( $id ) ),
			'reason' => $reason,
		);
	}

	/**
	 * Distinct positive integers.
	 *
	 * @param array<mixed> $ids IDs.
	 * @return int[]
	 */
	private function clean( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * A UTC database date in the site time zone.
	 *
	 * @param string $utc Y-m-d H:i:s in UTC.
	 */
	private function local( string $utc ): string {
		return get_date_from_gmt( $utc, 'Y-m-d H:i:s' );
	}

	/**
	 * Login of the user, the ID when the user is gone, empty for 0.
	 *
	 * @param int $user_id User ID.
	 */
	private function user( int $user_id ): string {
		if ( ! $user_id ) {
			return '';
		}
		$user = get_userdata( $user_id );
		return $user ? $user->user_login : (string) $user_id;
	}

	/**
	 * One CSV line; cells that start like a formula get a leading apostrophe.
	 *
	 * @param string[] $cells Cells.
	 */
	private function line( array $cells ): string {
		$out = array();
		foreach ( $cells as $cell ) {
			if ( '' !== $cell && false !== strpos( "=+-@\t\r", $cell[0] ) ) {
				$cell = "'" . $cell;
			}
			$out[] = '"' . str_replace( '"', '""', $cell ) . '"';
		}
		return implode( ',', $out ) . "\r\n";
	}
}
