<?php
/**
 * The Network Admin table: one row per subsite, read-only (SPEC §9 component 17, F11).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Admin;

use WP_List_Table;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Per subsite: its last scan summary and its place in the network scan. Per row it reads the site's
 * blog details and its `perfum_scan` option, with no switch_to_blog() in this class and no write of any kind.
 */
final class NetworkTable extends WP_List_Table {

	/**
	 * Network scan state.
	 *
	 * @var array<string,mixed>
	 */
	private array $state;

	/**
	 * Page, from 1.
	 *
	 * @var int
	 */
	private int $page = 1;

	/**
	 * Set the network state.
	 *
	 * @param array<string,mixed> $state State from NetworkScreen::state().
	 */
	public function __construct( array $state ) {
		parent::__construct(
			array(
				'singular' => 'site',
				'plural'   => 'sites',
				'ajax'     => false,
			)
		);
		$this->state = $state;
	}

	/**
	 * Choose the page.
	 *
	 * @param int $page Page, from 1.
	 */
	public function set_page( int $page ): void {
		$this->page = max( 1, $page );
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'site'      => __( 'Site', 'performant-unused-media' ),
			'last_scan' => __( 'Last scan', 'performant-unused-media' ),
			'used'      => __( 'Used', 'performant-unused-media' ),
			'unused'    => __( 'Unused', 'performant-unused-media' ),
			'cant_tell' => __( "Can't tell", 'performant-unused-media' ),
			'held'      => __( 'Held', 'performant-unused-media' ),
			'status'    => __( 'Status', 'performant-unused-media' ),
		);
	}

	/**
	 * Load this page of subsites: one get_sites for the page, one count.
	 */
	public function prepare_items(): void {
		$args  = array(
			'deleted'  => 0,
			'archived' => 0,
			'spam'     => 0,
			'orderby'  => 'id',
			'order'    => 'ASC',
		);
		$total = (int) get_sites( $args + array( 'count' => true ) );
		$paged = $args + array(
			'number' => NetworkScreen::PER_PAGE,
			'offset' => ( $this->page - 1 ) * NetworkScreen::PER_PAGE,
		);
		$sites = get_sites( $paged );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => NetworkScreen::PER_PAGE,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'site' );
		$this->items           = array();
		foreach ( $sites as $site ) {
			$this->items[] = $this->item( $site );
		}
	}

	/**
	 * One row's data.
	 *
	 * @param \WP_Site $site Subsite.
	 * @return array<string,mixed>
	 */
	private function item( $site ): array {
		$id     = (int) $site->blog_id;
		$job    = get_blog_option( $id, 'perfum_scan', array() );
		$last   = is_array( $job ) && is_array( $job['data']['last'] ?? null ) ? $job['data']['last'] : array();
		$counts = is_array( $last['counts'] ?? null ) ? $last['counts'] : array();
		return array(
			'id'           => $id,
			'name'         => '' !== (string) $site->blogname ? (string) $site->blogname : (string) $site->domain . $site->path,
			'url'          => get_admin_url( $id, 'upload.php?page=' . Screen::SLUG ),
			'finished'     => (int) ( $last['finished'] ?? 0 ),
			'used'         => (int) ( $counts['used'] ?? 0 ),
			'unused'       => (int) ( $counts['unused'] ?? 0 ),
			'unused_bytes' => (int) ( $last['unused_bytes'] ?? 0 ),
			'cant_tell'    => (int) ( $counts['cant_tell'] ?? 0 ),
			'held'         => (int) ( $last['held'] ?? 0 ),
			'status'       => $this->status( $id, $job ),
		);
	}

	/**
	 * The status text for a site in the network scan, '' when it is not part of one.
	 *
	 * @param int   $id  Blog ID.
	 * @param mixed $job The site's own scan job, for the step.
	 */
	private function status( int $id, $job ): string {
		$sites = $this->state['sites'];
		if ( isset( $sites[ $id ] ) ) {
			switch ( $sites[ $id ]['state'] ) {
				case 'done':
					return __( 'Done', 'performant-unused-media' );
				case 'gone':
					return __( 'Deleted during the scan', 'performant-unused-media' );
				case 'cancelled':
					return __( 'Cancelled on the site', 'performant-unused-media' );
			}
			/* translators: %s: the cause. */
			return sprintf( __( 'Failed: %s', 'performant-unused-media' ), (string) $sites[ $id ]['error'] );
		}
		if ( 'running' !== $this->state['state'] ) {
			return '';
		}
		if ( (int) $this->state['current'] === $id ) {
			$data = is_array( $job ) ? ( $job['data']['current'] ?? array() ) : array();
			/* translators: 1: step number, 2: step count. */
			return sprintf( __( 'Scanning: step %1$d of %2$d', 'performant-unused-media' ), max( 1, (int) ( $data['phase_index'] ?? 1 ) ), (int) ( $data['phase_count'] ?? 0 ) );
		}
		return in_array( $id, array_map( 'intval', $this->state['queue'] ), true ) ? __( 'Queued', 'performant-unused-media' ) : '';
	}

	/**
	 * Site column: the name, linked to that site's own screen.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_site( $item ): string {
		return '<a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['name'] ) . '</a>';
	}

	/**
	 * Every other column.
	 *
	 * @param array<string,mixed> $item        Row.
	 * @param string              $column_name Column.
	 */
	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'last_scan':
				return $item['finished'] ? esc_html( (string) wp_date( get_option( 'date_format' ), $item['finished'] ) ) : esc_html__( 'Never', 'performant-unused-media' );
			case 'unused':
				return esc_html( $item['finished'] ? number_format_i18n( $item['unused'] ) . ' (' . (string) size_format( $item['unused_bytes'] ) . ')' : '' );
			case 'used':
			case 'cant_tell':
			case 'held':
				return esc_html( $item['finished'] ? number_format_i18n( $item[ $column_name ] ) : '' );
			case 'status':
				return esc_html( $item['status'] );
		}
		return '';
	}

	/**
	 * Message when there are no subsites.
	 */
	public function no_items(): void {
		esc_html_e( 'No sites.', 'performant-unused-media' );
	}
}
