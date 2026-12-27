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
	 * Tab being shown: all, used, unused, cant_tell or held.
	 *
	 * @var string
	 */
	private string $tab;

	/**
	 * Counts per tab, loaded once.
	 *
	 * @var array<string,int>|null
	 */
	private ?array $counts = null;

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
			'held'      => __( 'Held', 'performant-unused-media' ),
		);
	}

	/**
	 * Counts per tab: the scan's, plus the files on hold.
	 *
	 * @return array<string,int>
	 */
	public function counts(): array {
		if ( null === $this->counts ) {
			$store        = new Store();
			$scan_id      = (int) $this->scan['id'];
			$counts       = (array) ( $this->scan['counts'] ?? $store->counts( $scan_id ) );
			$this->counts = array_map( 'intval', $counts ) + array( 'held' => $store->held_count( $scan_id ) );
		}
		return $this->counts;
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		$columns = array(
			'file'  => __( 'File', 'performant-unused-media' ),
			'state' => __( 'State', 'performant-unused-media' ),
			'size'  => __( 'Size', 'performant-unused-media' ),
		);
		if ( 'held' === $this->tab ) {
			$columns['held_since'] = __( 'Held since', 'performant-unused-media' );
			$columns['offered']    = __( 'Delete offered from', 'performant-unused-media' );
		} else {
			$columns['where'] = __( 'Where', 'performant-unused-media' );
		}
		if ( $this->get_bulk_actions() ) {
			$columns = array( 'cb' => '<input type="checkbox">' ) + $columns;
		}
		return $columns;
	}

	/**
	 * Hold on the Unused and All tabs, Restore and Delete on Held (Used and Can't tell files are never offered).
	 *
	 * @return array<string,string>
	 */
	protected function get_bulk_actions() {
		if ( 'held' === $this->tab ) {
			return array(
				'restore' => __( 'Restore', 'performant-unused-media' ),
				'delete'  => __( 'Delete permanently…', 'performant-unused-media' ),
			);
		}
		return in_array( $this->tab, array( 'all', 'unused' ), true ) ? array( 'hold' => __( 'Hold', 'performant-unused-media' ) ) : array();
	}

	/**
	 * Only size sorts; it starts descending.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	protected function get_sortable_columns() {
		return 'held' === $this->tab ? array() : array( 'size' => array( 'size', true ) );
	}

	/**
	 * The tabs, with counts.
	 *
	 * @return array<string,string>
	 */
	protected function get_views() {
		$counts = $this->counts();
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
		$views['orphans'] = self::orphans_link( 'orphans' === $this->tab, 'held' !== $this->tab );
		return $views;
	}

	/**
	 * The fifth view, "No media entry (n)"; no count before a listing exists.
	 *
	 * @param bool $current    This view is the one shown.
	 * @param bool $with_count Read the count. The Held tab leaves it out: its page is at the 15-query limit (SPEC §10).
	 */
	public static function orphans_link( bool $current, bool $with_count = true ): string {
		$url   = add_query_arg(
			array(
				'page' => 'performant-unused-media',
				'tab'  => 'orphans',
			),
			admin_url( 'upload.php' )
		);
		$count = $with_count ? OrphanTable::count() : null;
		return sprintf(
			'<a href="%s"%s>%s%s</a>',
			esc_url( $url ),
			$current ? ' class="current" aria-current="page"' : '',
			esc_html__( 'No media entry', 'performant-unused-media' ),
			null === $count ? '' : ' <span class="count">(' . (int) $count . ')</span>'
		);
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
		$total                 = $this->counts()[ $this->tab ] ?? 0;
		$order                 = isset( $_GET['order'] ) && 'asc' === sanitize_key( wp_unslash( $_GET['order'] ) ) ? 'asc' : 'desc'; // phpcs:ignore WordPress.Security.NonceVerification
		$page                  = max( 1, $this->get_pagenum() );
		$rows                  = 'held' === $this->tab
			? $store->held_page( $scan_id, $page, Api::PER_PAGE )
			: $store->page( $scan_id, 'all' === $this->tab ? null : $this->tab, 'size', $order, $page, Api::PER_PAGE );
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
		$out   = $name . '<br>' . esc_html( $item['file'] );
		if ( 'held' === $this->tab ) {
			$out .= $this->row_actions( array( 'restore' => sprintf( '<a href="#" role="button" data-perfum-restore="%d">%s</a>', (int) $item['id'], esc_html__( 'Restore', 'performant-unused-media' ) ) ) );
		}
		return $out;
	}

	/**
	 * Checkbox: only Unused files that are not held, and every file on the Held tab.
	 *
	 * @param array<string,mixed> $item Item.
	 */
	public function column_cb( $item ): string {
		$can = 'held' === $this->tab || ( 'unused' === $item['state'] && ! $item['held_at'] );
		if ( ! $can ) {
			return '';
		}
		$name = '' === $item['title'] ? $item['file'] : $item['title'];
		/* translators: %s: file name */
		$label = sprintf( __( 'Select %s', 'performant-unused-media' ), $name );
		return sprintf( '<input type="checkbox" name="ids[]" value="%d" data-size="%d" data-title="%s" aria-label="%s">', (int) $item['id'], (int) $item['size'], esc_attr( $name ), esc_attr( $label ) );
	}

	/**
	 * Held since column (Held tab).
	 *
	 * @param array<string,mixed> $item Item.
	 */
	public function column_held_since( $item ): string {
		return esc_html( $this->date( $item['held_at'] ) );
	}

	/**
	 * Delete offered from column (Held tab): the hold plus 30 days.
	 *
	 * @param array<string,mixed> $item Item.
	 */
	public function column_offered( $item ): string {
		return esc_html( $this->date( $item['deletable_at'] ) );
	}

	/**
	 * A date in the site's time zone.
	 *
	 * @param int|null $time Timestamp.
	 */
	private function date( ?int $time ): string {
		return $time ? (string) wp_date( (string) get_option( 'date_format' ), $time ) : '';
	}

	/**
	 * State column.
	 *
	 * @param array<string,mixed> $item Item.
	 */
	public function column_state( $item ): string {
		$labels = self::tabs();
		$text   = esc_html( $labels[ $item['state'] ] ?? $item['state'] );
		if ( 'held' !== $this->tab && $item['held_at'] ) {
			/* translators: %s: date */
			$text .= '<br>' . esc_html( sprintf( __( 'Held since %s', 'performant-unused-media' ), $this->date( $item['held_at'] ) ) );
		}
		return $text;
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
			// Terms are never shown here; skipping them saves two queries a page.
			_prime_post_caches( array_values( array_unique( array_map( 'intval', $ids ) ) ), false, true );
		}
	}
}
