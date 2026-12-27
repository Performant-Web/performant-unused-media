<?php
/**
 * The read-only "No media entry" list (SPEC §9 component 18, F9).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Admin;

use Performant\UnusedMedia\Api;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Orphans\Finder;
use WP_List_Table;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Files in the uploads folders that no media entry owns. No checkbox, bulk action or row action:
 * nothing here can hold, move or delete a file (Must never 5 and 6).
 */
final class OrphanTable extends WP_List_Table {

	private const SHOWN_PLACES  = 3;
	private const SHOWN_FOLDERS = 20;

	/**
	 * State filter: all, referenced, unreferenced or cant_tell.
	 *
	 * @var string
	 */
	private string $state = 'all';

	/**
	 * Id of the listing being shown, 0 before the first.
	 *
	 * @var int
	 */
	private int $scan_id = 0;

	/**
	 * Number of files and bytes of the whole listing.
	 *
	 * @var array{count:int,bytes:int}
	 */
	private array $totals = array(
		'count' => 0,
		'bytes' => 0,
	);

	/**
	 * Job status from the finder.
	 *
	 * @var array<string,mixed>
	 */
	private array $status;

	/**
	 * Set up the table.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'orphan',
				'plural'   => 'orphans',
				'ajax'     => false,
			)
		);
		$this->status  = ( new Finder() )->status();
		$this->scan_id = (int) $this->status['scan_id'];
		$state         = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification
		$this->state   = isset( self::states()[ $state ] ) ? $state : 'all';
	}

	/**
	 * The state filter's values and labels.
	 *
	 * @return array<string,string>
	 */
	public static function states(): array {
		return array(
			'all'          => __( 'All', 'performant-unused-media' ),
			'referenced'   => __( 'Referenced', 'performant-unused-media' ),
			'unreferenced' => __( 'Not referenced', 'performant-unused-media' ),
			'cant_tell'    => __( "Can't tell", 'performant-unused-media' ),
		);
	}

	/**
	 * Files in the last listing, or null when there are none to count (one query).
	 */
	public static function count(): ?int {
		global $wpdb;
		$table = Lifecycle::table( 'orphans' ); // Callers have checked the tables exist.
		// The newest listing's rows (earlier ones are purged when a listing starts): one query on the busy screens.
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE scan_id = ( SELECT MAX(scan_id) FROM {$table} )" ); // phpcs:ignore WordPress.DB
		return $count > 0 ? $count : null;
	}

	/**
	 * Columns: no checkbox.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'file'     => __( 'File', 'performant-unused-media' ),
			'size'     => __( 'Size', 'performant-unused-media' ),
			'modified' => __( 'Modified', 'performant-unused-media' ),
			'state'    => __( 'State', 'performant-unused-media' ),
			'places'   => __( 'Places or cause', 'performant-unused-media' ),
		);
	}

	/**
	 * Print the whole view: texts by state, then the list.
	 */
	public function render_view(): void {
		$job = (string) $this->status['state'];
		echo '<div id="perfum-orphans" data-state="' . esc_attr( $job ) . '" data-polling="' . ( in_array( $job, array( 'running', 'cancelling' ), true ) ? 1 : 0 ) . '"';
		echo ' data-folder="' . esc_attr( $this->folder() ) . '">';
		echo '<div id="perfum-orphans-notice" class="notice notice-error inline" role="alert" hidden></div>';
		if ( in_array( $job, array( 'running', 'cancelling' ), true ) ) {
			$this->progress();
		} elseif ( 'failed' === $job ) {
			echo '<div class="notice notice-error inline"><p>';
			/* translators: %s: the cause */
			echo esc_html( sprintf( __( 'The listing stopped: %s', 'performant-unused-media' ), (string) $this->status['error'] ) );
			echo '</p></div>';
			$this->buttons( array( 'resume' => __( 'Resume', 'performant-unused-media' ) ), true );
		}
		if ( ! $this->scan_id ) {
			echo '<p>' . esc_html__( 'No listing yet. Files in the uploads year and month folders that no media entry owns are listed here, with where they are used. Nothing in this list can be held or deleted.', 'performant-unused-media' ) . '</p>';
			if ( ! in_array( $job, array( 'running', 'cancelling', 'failed' ), true ) ) {
				$this->buttons( array( 'start' => __( 'Find files with no media entry', 'performant-unused-media' ) ), true );
			}
			echo '</div>';
			return;
		}
		if ( ! in_array( $job, array( 'running', 'cancelling', 'failed' ), true ) ) {
			$this->buttons( array( 'start' => __( 'List again', 'performant-unused-media' ) ), false );
		}
		$this->unreadable();
		$this->prepare_items();
		if ( 0 === $this->totals['count'] ) {
			echo '<p>' . esc_html__( 'No files without a media entry', 'performant-unused-media' ) . '</p></div>';
			return;
		}
		/* translators: 1: number of files, 2: their total size */
		echo '<p>' . esc_html( sprintf( _n( '%1$d file without a media entry, %2$s in total.', '%1$d files without a media entry, %2$s in total.', $this->totals['count'], 'performant-unused-media' ), $this->totals['count'], size_format( $this->totals['bytes'] ) ) ) . '</p>';
		$this->filter_form();
		$this->display();
		echo '</div>';
	}

	/**
	 * Folder being listed (YYYY/MM), from the job's cursor; '' when not known.
	 */
	private function folder(): string {
		$cursor = \Performant\UnusedMedia\Core\Jobs::status( Finder::JOB )['cursor'];
		return is_array( $cursor ) && isset( $cursor['folder'] ) ? (string) $cursor['folder'] : '';
	}

	/**
	 * "Listing folder …" and Cancel.
	 */
	private function progress(): void {
		/* translators: 1: folder such as 2025/03, 2: number of files read */
		$template = __( 'Listing folder %1$s: %2$d files read', 'performant-unused-media' );
		$line     = sprintf( $template, $this->folder(), (int) $this->status['done'] );
		echo '<p id="perfum-orphans-progress" data-template="' . esc_attr( $template ) . '">' . esc_html( $line ) . '</p>';
		$this->buttons( array( 'cancel' => __( 'Cancel', 'performant-unused-media' ) ), false );
	}

	/**
	 * Buttons that post to /orphans/scan.
	 *
	 * @param array<string,string> $buttons Action => label.
	 * @param bool                 $primary First button is the primary one.
	 */
	private function buttons( array $buttons, bool $primary ): void {
		echo '<p>';
		foreach ( $buttons as $action => $label ) {
			printf( '<button type="button" class="button%s" data-perfum-orphans="%s">%s</button> ', $primary ? ' button-primary' : '', esc_attr( $action ), esc_html( $label ) );
		}
		echo '</p>';
	}

	/**
	 * Warning for folders the listing could not read.
	 */
	private function unreadable(): void {
		$folders = array_map( 'strval', (array) $this->status['unreadable'] );
		$count   = max( (int) $this->status['unreadable_count'], count( $folders ) );
		if ( $count < 1 ) {
			return;
		}
		$list = implode( ', ', array_slice( $folders, 0, self::SHOWN_FOLDERS ) );
		if ( $count > self::SHOWN_FOLDERS ) {
			/* translators: %d: number of folders not listed */
			$list .= ' ' . sprintf( __( 'and %d more', 'performant-unused-media' ), $count - self::SHOWN_FOLDERS );
		}
		/* translators: %s: folders */
		echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'Could not read these folders: %s. The other folders are listed.', 'performant-unused-media' ), $list ) ) . '</p></div>';
	}

	/**
	 * The state filter.
	 */
	private function filter_form(): void {
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( Screen::SLUG ) . '"><input type="hidden" name="tab" value="orphans">';
		echo '<p><label for="perfum-orphan-state" class="screen-reader-text">' . esc_html__( 'State', 'performant-unused-media' ) . '</label><select name="state" id="perfum-orphan-state">';
		foreach ( self::states() as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $this->state, $value, false ), esc_html( $label ) );
		}
		echo '</select> <input type="submit" class="button" value="' . esc_attr__( 'Filter', 'performant-unused-media' ) . '"></p></form>';
	}

	/**
	 * Load one page: size descending, then path ascending, as GET /orphans.
	 */
	public function prepare_items(): void {
		global $wpdb;
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$table                 = Lifecycle::table( 'orphans' );
		$sums                  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT state, COUNT(*) AS n, SUM(size) AS bytes FROM {$table} WHERE scan_id = %d GROUP BY state", $this->scan_id ) ); // phpcs:ignore WordPress.DB
		$shown                 = 0;
		foreach ( $sums as $sum ) {
			$this->totals['count'] += (int) $sum->n;
			$this->totals['bytes'] += (int) $sum->bytes;
			if ( 'all' === $this->state || $sum->state === $this->state ) {
				$shown += (int) $sum->n;
			}
		}

		$page  = max( 1, $this->get_pagenum() );
		$where = 'all' === $this->state ? '' : $wpdb->prepare( ' AND state = %s', $this->state );
		$rows  = $shown ? $wpdb->get_results( $wpdb->prepare( "SELECT path, size, modified, state, cause, places, places_count FROM {$table} WHERE scan_id = %d{$where} ORDER BY size DESC, path ASC LIMIT %d OFFSET %d", $this->scan_id, Api::PER_PAGE, ( $page - 1 ) * Api::PER_PAGE ), ARRAY_A ) : array(); // phpcs:ignore WordPress.DB

		$this->items = (array) $rows;
		$this->set_pagination_args(
			array(
				'total_items' => $shown,
				'per_page'    => Api::PER_PAGE,
			)
		);
	}

	/**
	 * File column: path, linked to its URL, in a new tab.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_file( $item ): string {
		$url = trailingslashit( wp_get_upload_dir()['baseurl'] ) . (string) $item['path'];
		return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( (string) $item['path'] ) . '</a>';
	}

	/**
	 * Size column.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_size( $item ): string {
		return esc_html( (string) size_format( (int) $item['size'] ) );
	}

	/**
	 * Modified column.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_modified( $item ): string {
		return esc_html( (string) wp_date( get_option( 'date_format' ), (int) strtotime( (string) $item['modified'] . ' UTC' ) ) );
	}

	/**
	 * State column.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_state( $item ): string {
		return esc_html( self::states()[ (string) $item['state'] ] ?? (string) $item['state'] );
	}

	/**
	 * Places, or the cause when there are none.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_places( $item ): string {
		$places = json_decode( (string) $item['places'], true );
		$places = is_array( $places ) ? array_map( 'strval', array_values( $places ) ) : array();
		if ( ! $places ) {
			return esc_html( (string) $item['cause'] );
		}
		$text = implode( ', ', array_slice( $places, 0, self::SHOWN_PLACES ) );
		$more = max( (int) $item['places_count'], count( $places ) ) - self::SHOWN_PLACES;
		if ( $more > 0 ) {
			/* translators: %d: number of places not listed */
			$text .= ' ' . sprintf( __( 'and %d more', 'performant-unused-media' ), $more );
		}
		return esc_html( $text );
	}

	/**
	 * No row actions (and no "show more details" toggle they come with).
	 *
	 * @param object $item        Row.
	 * @param string $column_name Column.
	 * @param string $primary     Primary column.
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		unset( $item, $column_name, $primary );
		return '';
	}

	/**
	 * Only the pager: no bulk actions.
	 *
	 * @param string $which Position.
	 */
	protected function display_tablenav( $which ) {
		echo '<div class="tablenav ' . esc_attr( $which ) . '">';
		$this->pagination( 'top' === $which ? 'top' : 'bottom' );
		echo '</div>';
	}

	/**
	 * No bulk actions.
	 *
	 * @param string $which Position.
	 */
	protected function bulk_actions( $which = '' ) {
		unset( $which );
	}
}
