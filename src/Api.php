<?php
/**
 * REST routes for the scan and the list (SPEC §9 component 13, F1, F7).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia;

use Performant\UnusedMedia\Admin\NetworkScreen;
use Performant\UnusedMedia\Core\Jobs;
use Performant\UnusedMedia\Hold\Deleter;
use Performant\UnusedMedia\Hold\Holder;
use Performant\UnusedMedia\Results\Store;
use Performant\UnusedMedia\Scan\Index;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Scan\Schedule;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Every route needs manage_options; cookie requests also need the wp_rest nonce (core enforces it).
 */
final class Api {

	public const NAMESPACE = 'performant-unused-media/v1';
	public const PER_PAGE  = 50;

	/**
	 * The scan job.
	 *
	 * @var Planner
	 */
	private Planner $planner;

	/**
	 * Set the planner.
	 *
	 * @param Planner $planner Scan job.
	 */
	public function __construct( Planner $planner ) {
		$this->planner = $planner;
	}

	/**
	 * Whether the last finished scan found a file in use; reads the saved result, never scans.
	 *
	 * @param int $attachment_id Media ID.
	 * @return bool|null True used, false unused, null for "Can't tell", a file not in the scan, or no scan.
	 */
	public static function is_used( int $attachment_id ): ?bool {
		$last = ( new Planner() )->last();
		if ( ! $last || $attachment_id <= 0 ) {
			return null;
		}
		$row   = ( new Store() )->get( (int) $last['id'], $attachment_id );
		$state = $row['state'] ?? '';
		return 'used' === $state ? true : ( 'unused' === $state ? false : null );
	}

	/**
	 * Hook the routes.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public function routes(): void {
		$can = array( $this, 'can_manage' );
		foreach ( array(
			'scan'        => 'start',
			'scan/cancel' => 'cancel',
			'scan/resume' => 'resume',
		) as $path => $method ) {
			register_rest_route(
				self::NAMESPACE,
				'/' . $path,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $method ),
					'permission_callback' => $can,
				)
			);
		}
		register_rest_route(
			self::NAMESPACE,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'status' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/schedule',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'schedule' ),
				'permission_callback' => $can,
				'args'                => array(
					'interval' => array(
						'type'     => 'string',
						'enum'     => array( 'off', 'daily', 'weekly' ),
						'required' => true,
					),
				),
			)
		);
		$this->orphan_routes( $can );
		$this->network_routes();
		$this->hold_routes( $can );
		$this->delete_routes( $can );
		register_rest_route(
			self::NAMESPACE,
			'/items',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'items' ),
				'permission_callback' => $can,
				'args'                => array(
					'state'   => array(
						'type'    => 'string',
						'enum'    => array( 'all', 'used', 'unused', 'cant_tell', 'held' ),
						'default' => 'all',
					),
					'orderby' => array(
						'type'    => 'string',
						'enum'    => array( 'size', 'id' ),
						'default' => 'size',
					),
					'order'   => array(
						'type'    => 'string',
						'enum'    => array( 'asc', 'desc' ),
						'default' => 'desc',
					),
					'page'    => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
				),
			)
		);
	}

	/**
	 * The network scan routes: only on a network with the plugin network-activated.
	 */
	private function network_routes(): void {
		if ( ! NetworkScreen::enabled() ) {
			return;
		}
		$can = static fn(): bool => current_user_can( 'manage_network_options' );
		register_rest_route(
			self::NAMESPACE,
			'/network/scan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'network_start' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/network/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'network_status' ),
				'permission_callback' => $can,
				'args'                => array(
					'page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
				),
			)
		);
	}

	/**
	 * POST /network/scan.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function network_start() {
		$state = ( new NetworkScreen( $this->planner ) )->start();
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		return new WP_REST_Response( $state, 202 );
	}

	/**
	 * GET /network/status.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function network_status( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( ( new NetworkScreen( $this->planner ) )->status( (int) $request['page'] ), 200 );
	}

	/**
	 * The two hold routes.
	 *
	 * @param callable $can Permission callback.
	 */
	private function hold_routes( callable $can ): void {
		foreach ( array(
			'hold'    => array( 'hold', 20 ),
			'restore' => array( 'restore', 100 ),
		) as $path => $set ) {
			register_rest_route(
				self::NAMESPACE,
				'/' . $path,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $set[0] ),
					'permission_callback' => $can,
					'args'                => array(
						'ids' => array(
							'type'     => 'array',
							'required' => true,
							'minItems' => 1,
							'maxItems' => $set[1],
							'items'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						),
					),
				)
			);
		}
	}

	/**
	 * POST /delete and GET /deleted.csv.
	 *
	 * @param callable $can Permission callback.
	 */
	private function delete_routes( callable $can ): void {
		register_rest_route(
			self::NAMESPACE,
			'/delete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'delete' ),
				'permission_callback' => $can,
				'args'                => array(
					'ids'     => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => 10000,
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'check'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'confirm' => array(
						'type'    => 'integer',
						'default' => -1,
					),
					'offset'  => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/deleted.csv',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'deleted_csv' ),
				'permission_callback' => $can,
				'args'                => array(
					'since' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * POST /delete: check mode or one batch of the confirmed list.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete( WP_REST_Request $request ) {
		if ( in_array( $this->planner->status()['state'], array( 'running', 'cancelling' ), true ) ) {
			return new WP_Error( 'perfum_job_running', __( 'A scan is running. Try again when it has finished.', 'performant-unused-media' ), array( 'status' => 409 ) );
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $request['ids'] ) ) ) );
		try {
			$deleter = new Deleter( new Holder( new Index(), new Store(), $this->planner ), new Store(), $this->planner );
			if ( $request['check'] ) {
				if ( count( $ids ) > Deleter::BATCH ) {
					return new WP_Error( 'rest_invalid_param', __( 'Check at most 20 files at once.', 'performant-unused-media' ), array( 'status' => 400 ) );
				}
				return new WP_REST_Response( $deleter->check( $ids ), 200 );
			}
			if ( count( $ids ) !== (int) $request['confirm'] ) {
				return new WP_Error( 'perfum_confirm_mismatch', __( 'The number typed does not match the number of files.', 'performant-unused-media' ), array( 'status' => 400 ) );
			}
			return new WP_REST_Response( $deleter->delete( $ids, (int) $request['offset'] ), 200 );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'perfum_database_error', $e->getMessage(), array( 'status' => 500 ) );
		}
	}

	/**
	 * GET /deleted.csv: the text is sent raw, as a download.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function deleted_csv( WP_REST_Request $request ): WP_REST_Response {
		$deleter  = new Deleter( new Holder( new Index(), new Store(), $this->planner ), new Store(), $this->planner );
		$response = new WP_REST_Response( $deleter->csv( (int) $request['since'] ), 200 );
		$response->header( 'Content-Type', 'text/csv; charset=utf-8' );
		$response->header( 'Content-Disposition', 'attachment; filename="unused-media-deleted-' . gmdate( 'Y-m-d' ) . '.csv"' );
		add_filter(
			'rest_pre_serve_request',
			static function ( $served, $result ) use ( $response ) {
				if ( $result !== $response ) {
					return $served;
				}
				echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput -- CSV text, not HTML.
				return true;
			},
			10,
			2
		);
		return $response;
	}

	/**
	 * POST /hold.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function hold( WP_REST_Request $request ) {
		return $this->hold_action( 'hold', $request );
	}

	/**
	 * POST /restore.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore( WP_REST_Request $request ) {
		return $this->hold_action( 'restore', $request );
	}

	/**
	 * Run hold or restore. Hold waits while a scan rewrites the results; restore only removes the flag, so it always runs.
	 *
	 * @param string          $action  hold or restore.
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	private function hold_action( string $action, WP_REST_Request $request ) {
		if ( 'hold' === $action && in_array( $this->planner->status()['state'], array( 'running', 'cancelling' ), true ) ) {
			return new WP_Error( 'perfum_job_running', __( 'A scan is running. Try again when it has finished.', 'performant-unused-media' ), array( 'status' => 409 ) );
		}
		try {
			$holder = new Holder( new Index(), new Store(), $this->planner );
			return new WP_REST_Response( $holder->$action( (array) $request['ids'] ), 200 );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'perfum_database_error', $e->getMessage(), array( 'status' => 500 ) );
		}
	}

	/**
	 * Permission check for every route.
	 */
	public function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * POST /scan.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function start() {
		$missing = Lifecycle::verify();
		if ( $missing ) {
			return new WP_Error(
				'perfum_tables_missing',
				/* translators: %s: table names */
				sprintf( __( 'Database tables are missing: %s. Deactivate and activate the plugin to create them.', 'performant-unused-media' ), implode( ', ', $missing ) ),
				array( 'status' => 500 )
			);
		}
		$started = $this->planner->start();
		if ( is_wp_error( $started ) ) {
			$started->add_data( array( 'status' => 409 ) );
			return $started;
		}
		return $this->accepted();
	}

	/**
	 * POST /scan/cancel.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel() {
		if ( ! $this->planner->cancel() ) {
			return new WP_Error( 'perfum_not_running', __( 'No scan is running.', 'performant-unused-media' ), array( 'status' => 409 ) );
		}
		return $this->accepted();
	}

	/**
	 * POST /scan/resume.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function resume() {
		if ( ! $this->planner->resume() ) {
			return new WP_Error( 'perfum_not_failed', __( 'The last scan did not fail, so there is nothing to resume.', 'performant-unused-media' ), array( 'status' => 409 ) );
		}
		return $this->accepted();
	}

	/**
	 * POST /schedule: choose the automatic scan interval and return its status.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function schedule( WP_REST_Request $request ): WP_REST_Response {
		$schedule = new Schedule( $this->planner );
		$schedule->set( (string) $request['interval'] );
		return new WP_REST_Response( $schedule->status(), 200 );
	}

	/**
	 * GET /status.
	 */
	public function status(): WP_REST_Response {
		return new WP_REST_Response( $this->planner->status(), 200 );
	}

	/**
	 * GET /items.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function items( WP_REST_Request $request ): WP_REST_Response {
		$last  = $this->planner->last();
		$empty = array(
			'all'       => 0,
			'used'      => 0,
			'unused'    => 0,
			'cant_tell' => 0,
			'held'      => 0,
		);
		$body  = array(
			'scan'         => null,
			'counts'       => $empty,
			'unused_bytes' => 0,
			'items'        => array(),
			'total'        => 0,
			'pages'        => 0,
		);
		if ( ! $last ) {
			return new WP_REST_Response( $body, 200 );
		}
		$scan_id = (int) $last['id'];
		$store   = new Store();
		$state   = (string) $request['state'];
		$counts  = $store->counts( $scan_id ) + array( 'held' => $store->held_count( $scan_id ) );
		$total   = (int) $counts[ $state ];
		$rows    = 'held' === $state
			? $store->held_page( $scan_id, (int) $request['page'], self::PER_PAGE )
			: $store->page( $scan_id, 'all' === $state ? null : $state, 'id' === $request['orderby'] ? 'media_id' : 'size', (string) $request['order'], (int) $request['page'], self::PER_PAGE );
		$places  = $store->places( $scan_id, array_column( $rows, 'media_id' ) );
		$this->prime( $rows, $places );

		$body['scan']         = array(
			'id'       => $scan_id,
			'finished' => (int) ( $last['finished'] ?? 0 ),
		);
		$body['counts']       = $counts;
		$body['unused_bytes'] = $store->unused_bytes( $scan_id );
		$body['total']        = $total;
		$body['pages']        = (int) ceil( $total / self::PER_PAGE );
		foreach ( $rows as $row ) {
			$body['items'][] = self::format_item( $row, $places[ $row['media_id'] ] ?? array() );
		}
		return new WP_REST_Response( $body, 200 );
	}

	/**
	 * What the list shows for one results row.
	 *
	 * @param array<string,mixed>            $row    Store row.
	 * @param array<int,array<string,mixed>> $places Store places for this file.
	 * @return array<string,mixed>
	 */
	public static function format_item( array $row, array $places ): array {
		$id   = (int) $row['media_id'];
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		$held = (int) get_post_meta( $id, Holder::META, true );
		$out  = array();
		foreach ( $places as $place ) {
			$out[] = array(
				'type'      => (string) $place['type'],
				'label'     => (string) $place['label'],
				'edit_link' => self::edit_link( (string) $place['type'], (int) $place['source_id'] ),
			);
		}
		return array(
			'id'           => $id,
			'title'        => wp_strip_all_tags( get_the_title( $id ) ),
			'file'         => wp_basename( $file ),
			'mime'         => (string) get_post_mime_type( $id ),
			'size'         => (int) $row['size'],
			'state'        => (string) $row['state'],
			'cause'        => (string) $row['cause'],
			'cause_text'   => self::cause_text( (string) $row['cause'] ),
			'places'       => $out,
			'places_count' => (int) $row['evidence_count'],
			'held_at'      => $held ? $held : null,
			'deletable_at' => $held ? $held + Deleter::hold_days() * DAY_IN_SECONDS : null,
		);
	}

	/**
	 * The link to edit the place, or null.
	 *
	 * @param string $type      Place type.
	 * @param int    $source_id Post or term ID.
	 */
	private static function edit_link( string $type, int $source_id ): ?string {
		switch ( $type ) {
			case 'content':
			case 'featured':
			case 'meta':
			case 'attached':
			case 'woo_gallery':
			case 'woo_variation':
				$link = $source_id ? get_edit_post_link( $source_id, 'raw' ) : '';
				return $link ? $link : null;
			case 'woo_category':
				$link = $source_id ? get_edit_term_link( $source_id, 'product_cat' ) : '';
				return is_string( $link ) && $link ? $link : null;
			case 'widget':
				return admin_url( 'widgets.php' );
			case 'theme_mod':
			case 'site_icon':
			case 'custom_logo':
				return admin_url( 'customize.php' );
		}
		return null;
	}

	/**
	 * Plain-words reason a file is kept, for a cause code ('' when none).
	 *
	 * @param string $cause Cause code.
	 */
	public static function cause_text( string $cause ): string {
		$last = Jobs::data( Planner::JOB )['last'] ?? array();
		switch ( $cause ) {
			case 'incomplete':
				return __( 'Not checked yet: the scan did not finish.', 'performant-unused-media' );
			case 'missing_file':
				return __( 'The file is not on this server (offloaded media?), so it is kept.', 'performant-unused-media' );
			case 'builder':
				/* translators: %s: page builder names */
				return sprintf( __( 'An untested page builder is active (%s), so files not found in use are kept.', 'performant-unused-media' ), implode( ', ', (array) ( $last['builders'] ?? array() ) ) );
			case 'unreadable':
				$n = (int) ( $last['unreadable_count'] ?? 0 );
				/* translators: %d: number of values */
				return sprintf( _n( '%d value could not be read, so files not found in use are kept.', '%d values could not be read, so files not found in use are kept.', $n, 'performant-unused-media' ), $n );
		}
		return '';
	}

	/**
	 * Load the page's posts and meta in bulk.
	 *
	 * @param array<int,array<string,mixed>>            $rows   Rows.
	 * @param array<int,array<int,array<string,mixed>>> $places Places by media ID.
	 */
	private function prime( array $rows, array $places ): void {
		$ids = array_column( $rows, 'media_id' );
		foreach ( $places as $list ) {
			foreach ( $list as $place ) {
				if ( $place['source_id'] > 0 && ! in_array( $place['type'], array( 'woo_category' ), true ) ) {
					$ids[] = $place['source_id'];
				}
			}
		}
		if ( $ids ) {
			_prime_post_caches( array_values( array_unique( array_map( 'intval', $ids ) ) ) );
		}
	}

	/**
	 * The two orphan routes. None takes a file path: nothing can act on a listed file (F9, SPEC §7).
	 *
	 * @param callable $can Permission callback.
	 */
	private function orphan_routes( callable $can ): void {
		register_rest_route(
			self::NAMESPACE,
			'/orphans/scan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'orphans_scan' ),
				'permission_callback' => $can,
				'args'                => array(
					'action' => array(
						'type'    => 'string',
						'enum'    => array( 'start', 'cancel', 'resume' ),
						'default' => 'start',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/orphans',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'orphans' ),
				'permission_callback' => $can,
				'args'                => array(
					'page'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'state' => array(
						'type'    => 'string',
						'enum'    => array( 'all', 'referenced', 'unreferenced', 'cant_tell' ),
						'default' => 'all',
					),
				),
			)
		);
	}

	/**
	 * POST /orphans/scan: start, cancel or resume the listing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function orphans_scan( WP_REST_Request $request ) {
		$finder = new Orphans\Finder();
		$action = (string) $request['action'];
		if ( 'cancel' === $action ) {
			return $finder->cancel()
				? new WP_REST_Response( $finder->status(), 200 )
				: new WP_Error( 'perfum_orphans_not_running', __( 'No file listing is running.', 'performant-unused-media' ), array( 'status' => 409 ) );
		}
		if ( 'resume' === $action ) {
			return $finder->resume()
				? new WP_REST_Response( $finder->status(), 202 )
				: new WP_Error( 'perfum_orphans_not_failed', __( 'The last file listing did not stop early, so there is nothing to resume.', 'performant-unused-media' ), array( 'status' => 409 ) );
		}
		$missing = Lifecycle::verify();
		if ( $missing ) {
			return $this->orphan_tables_missing( $missing );
		}
		$started = $finder->start();
		if ( is_wp_error( $started ) ) {
			return new WP_Error( 'perfum_orphans_running', __( 'A file listing is already running.', 'performant-unused-media' ), array( 'status' => 409 ) );
		}
		return new WP_REST_Response( $finder->status(), 202 );
	}

	/**
	 * GET /orphans: one page of the current listing, 50 rows, largest first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function orphans( WP_REST_Request $request ) {
		global $wpdb;
		$status = ( new Orphans\Finder() )->status();
		$job    = Jobs::status( Orphans\Finder::JOB );
		$counts = array(
			'all'          => 0,
			'referenced'   => 0,
			'unreferenced' => 0,
			'cant_tell'    => 0,
		);
		$body   = array(
			'job'              => array(
				'state'    => $status['state'],
				'phase'    => $status['phase'],
				'done'     => $status['done'],
				'total'    => $status['total'],
				'error'    => $status['error'],
				'started'  => $job['started'] ? gmdate( 'c', (int) $job['started'] ) : null,
				'finished' => $status['finished'] ? gmdate( 'c', (int) $job['updated'] ) : null,
			),
			'unreadable'       => $status['unreadable'],
			'unreadable_count' => $status['unreadable_count'],
			'counts'           => $counts,
			'bytes'            => 0,
			'items'            => array(),
			'page'             => (int) $request['page'],
			'pages'            => 0,
		);
		$scan   = (int) $status['scan_id'];
		if ( ! $scan ) {
			return new WP_REST_Response( $body, 200 );
		}
		$missing = Lifecycle::verify();
		if ( $missing ) {
			return $this->orphan_tables_missing( $missing );
		}
		$table = Lifecycle::table( 'orphans' );
		$sums  = $wpdb->get_results( $wpdb->prepare( "SELECT state, COUNT(*) AS n, SUM(size) AS bytes FROM {$table} WHERE scan_id = %d GROUP BY state", $scan ) ); // phpcs:ignore WordPress.DB
		foreach ( (array) $sums as $sum ) {
			if ( isset( $counts[ $sum->state ] ) ) {
				$counts[ $sum->state ] = (int) $sum->n;
			}
			$counts['all'] += (int) $sum->n;
			$body['bytes'] += (int) $sum->bytes;
		}
		$state = (string) $request['state'];
		$total = $counts[ $state ];
		$where = 'all' === $state ? '' : $wpdb->prepare( ' AND state = %s', $state );
		$rows  = $total ? $wpdb->get_results( $wpdb->prepare( "SELECT path, size, modified, state, cause, places, places_count FROM {$table} WHERE scan_id = %d{$where} ORDER BY size DESC, path ASC LIMIT %d OFFSET %d", $scan, self::PER_PAGE, ( (int) $request['page'] - 1 ) * self::PER_PAGE ) ) : array(); // phpcs:ignore WordPress.DB
		$base  = trailingslashit( wp_get_upload_dir()['baseurl'] );
		foreach ( (array) $rows as $row ) {
			$places          = json_decode( (string) $row->places, true );
			$body['items'][] = array(
				'path'         => $row->path,
				'url'          => $base . $row->path,
				'size'         => (int) $row->size,
				'modified'     => gmdate( 'c', (int) strtotime( $row->modified . ' UTC' ) ),
				'state'        => $row->state,
				'cause'        => $row->cause,
				'places'       => is_array( $places ) ? array_values( $places ) : array(),
				'places_count' => (int) $row->places_count,
			);
		}
		$body['counts'] = $counts;
		$body['pages']  = (int) ceil( $total / self::PER_PAGE );
		return new WP_REST_Response( $body, 200 );
	}

	/**
	 * 503 naming the missing tables.
	 *
	 * @param string[] $missing Short table names.
	 */
	private function orphan_tables_missing( array $missing ): WP_Error {
		return new WP_Error(
			'perfum_tables_missing',
			/* translators: %s: table names */
			sprintf( __( 'Database tables are missing: %s. Deactivate and activate the plugin to create them.', 'performant-unused-media' ), implode( ', ', $missing ) ),
			array( 'status' => 503 )
		);
	}

	/**
	 * 202 with the status body.
	 */
	private function accepted(): WP_REST_Response {
		return new WP_REST_Response( $this->planner->status(), 202 );
	}
}
