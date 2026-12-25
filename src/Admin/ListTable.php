<?php
/**
 * The list of files with their state, size and places (SPEC §9 component 12, F7).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Admin;

use Performant\UnusedMedia\Api;
use Performant\UnusedMedia\Results\Store;
use WP_List_Table;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * A native list table: 50 rows per page, sortable by size, one tab per state.
 */
final class ListTable extends WP_List_Table {

	private const SHOWN_PLACES = 20;

	/**
	 * Last scan summary.
	 *
	 * @var array<string,mixed>
	 */
	private array $scan;

	/**
	 * Tab being shown: all, used, unused or cant_tell.
	 *
	 * @var string
	 */
	private string $tab;

	/**
	 * Set the scan and the tab.
	 *
	 * @param array<string,mixed> $scan Last finished scan summary.
	 * @param string              $tab  Tab.
	 */
	public function __construct( array $scan, string $tab ) {
		parent::__construct(
			array(
				'singular' => 'file',
				'plural'   => 'files',
				'ajax'     => false,
			)
		);
		$this->scan = $scan;
		$this->tab  = $tab;
	}

	/**
	 * Tab slugs and their labels.
	 *
	 * @return array<string,string>
	 */
	public static function tabs(): array {
		return array(
			'all'       => __( 'All', 'performant-unused-media' ),
			'used'      => __( 'Used', 'performant-unused-media' ),
			'unused'    => __( 'Unused', 'performant-unused-media' ),
			'cant_tell' => __( "Can't tell", 'performant-unused-media' ),
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'file'  => __( 'File', 'performant-unused-media' ),
			'state' => __( 'State', 'performant-unused-media' ),
			'size'  => __( 'Size', 'performant-unused-media' ),
			'where' => __( 'Where', 'performant-unused-media' ),
		);
	}

	/**
	 * Only size sorts; it starts descending.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	protected function get_sortable_columns() {
		return array( 'size' => array( 'size', true ) );
	}

	/**
	 * The tabs, with counts.
	 *
	 * @return array<string,string>
	 */
	protected function get_views() {
		$counts = (array) ( $this->scan['counts'] ?? array() );
		$views  = array();
		foreach ( self::tabs() as $slug => $label ) {
			$url            = add_query_arg(
				array(
					'page' => 'performant-unused-media',
					'tab'  => $slug,
				),
				admin_url( 'upload.php' )
			);
			$current        = $slug === $this->tab ? ' class="current" aria-current="page"' : '';
			$views[ $slug ] = sprintf( '<a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url( $url ), $current, esc_html( $label ), (int) ( $counts[ $slug ] ?? 0 ) );
		}
		return $views;
	}

	/**
	 * Print the tabs.
	 */
	public function show_views(): void {
		$this->views();
	}

	/**
	 * Load one page of rows.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
		$scan_id               = (int) $this->scan['id'];
		$store                 = new Store();
		$counts                = (array) ( $this->scan['counts'] ?? $store->counts( $scan_id ) );
		$total                 = (int) ( $counts[ $this->tab ] ?? 0 );
		$order                 = isset( $_GET['order'] ) && 'asc' === sanitize_key( wp_unslash( $_GET['order'] ) ) ? 'asc' : 'desc'; // phpcs:ignore WordPress.Security.NonceVerification
		$page                  = max( 1, $this->get_pagenum() );
		$rows                  = $store->page( $scan_id, 'all' === $this->tab ? null : $this->tab, 'size', $order, $page, Api::PER_PAGE );
		$places                = $store->places( $scan_id, array_column( $rows, 'media_id' ) );
		$this->prime( $rows, $places );
		foreach ( $rows as $row ) {
			$this->items[] = Api::format_item( $row, $places[ $row['media_id'] ] ?? array() );
		}
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => Api::PER_PAGE,
			)
		);
	}

	/**
	 * Message for an empty tab.
	 */
	public function no_items(): void {
		esc_html_e( 'No files in this tab.', 'performant-unused-media' );
	}

	/**
	 * File column: title linked to the edit screen, then the file name.
	 *
	 * @param array<string,mixed> $item Item.
	 */
	public function column_file( $item ): string {
		$title = '' === $item['title'] ? __( '(no title)', 'performant-unused-media' ) : $item['title'];
		$link  = get_edit_post_link( (int) $item['id'], 'raw' );
		$name  = $link ? sprintf( '<a href="%s"><strong>%s</strong></a>', esc_url( $link ), esc_html( $title ) ) : '<strong>' . esc_html( $title ) . '</strong>';
		return $name . '<br>' . esc_html( $item['file'] );
	}

	/**
	 * State column.
	 *
	 * @param array<string,mixed> $item Item.
	 */
	public function column_state( $item ): string {
		$labels = self::tabs();
		return esc_html( $labels[ $item['state'] ] ?? $item['state'] );
	}

	/**
	 * Size column.
	 *
	 * @param array<string,mixed> $item Item.
	 */
	public function column_size( $item ): string {
		return esc_html( (string) size_format( (int) $item['size'] ) );
	}

	/**
	 * Where column: the places, or why there are none.
	 *
	 * @param array<string,mixed> $item Item.
	 */
	public function column_where( $item ): string {
		if ( 'cant_tell' === $item['state'] ) {
			return esc_html( '' !== $item['cause_text'] ? $item['cause_text'] : __( 'Not checked yet', 'performant-unused-media' ) );
		}
		if ( 'unused' === $item['state'] ) {
			$sources = (array) ( $this->scan['sources'] ?? array() );
			/* translators: %s: list of places that were checked */
			return esc_html( sprintf( __( 'Not found in: %s', 'performant-unused-media' ), implode( ', ', array_map( 'strval', $sources ) ) ) );
		}
		$out = array();
		foreach ( array_slice( $item['places'], 0, self::SHOWN_PLACES ) as $place ) {
			$out[] = $place['edit_link'] ? sprintf( '<a href="%s">%s</a>', esc_url( $place['edit_link'] ), esc_html( $place['label'] ) ) : esc_html( $place['label'] );
		}
		$more = (int) $item['places_count'] - count( $out );
		$text = implode( '<br>', $out );
		if ( $more > 0 ) {
			/* translators: %d: number of places not shown */
			$text .= '<br>' . esc_html( sprintf( __( 'and %d more', 'performant-unused-media' ), $more ) );
		}
		return $text;
	}

	/**
	 * Load the page's posts in bulk, so rows cost no extra queries.
	 *
	 * @param array<int,array<string,mixed>>            $rows   Rows.
	 * @param array<int,array<int,array<string,mixed>>> $places Places by media ID.
	 */
	private function prime( array $rows, array $places ): void {
		$ids = array_column( $rows, 'media_id' );
		foreach ( $places as $list ) {
			foreach ( array_slice( $list, 0, self::SHOWN_PLACES ) as $place ) {
				if ( $place['source_id'] > 0 && 'woo_category' !== $place['type'] ) {
					$ids[] = $place['source_id'];
				}
			}
		}
		if ( $ids ) {
			_prime_post_caches( array_values( array_unique( array_map( 'intval', $ids ) ) ) );
		}
	}
}
