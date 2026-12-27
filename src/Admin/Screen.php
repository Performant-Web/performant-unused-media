<?php
/**
 * Media → Unused Media: the scan, its progress and the list (SPEC §9 component 12, F1, F7).
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia\Admin;

use Performant\UnusedMedia\Hold\Deleter;
use Performant\UnusedMedia\Lifecycle;
use Performant\UnusedMedia\Scan\Planner;
use Performant\UnusedMedia\Scan\Schedule;

/**
 * One page, six states, checked in order. Assets load on this page only.
 */
final class Screen {

	public const SLUG = 'performant-unused-media';

	private const SHOWN_UNREADABLE = 20;

	/**
	 * Scan job.
	 *
	 * @var Planner
	 */
	private Planner $planner;

	/**
	 * Hook suffix of our page, '' until the menu is built.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Held count the list already read, to keep the page inside its query budget.
	 *
	 * @var int|null
	 */
	private ?int $held = null;

	/**
	 * Set the planner.
	 *
	 * @param Planner $planner Scan job.
	 */
	public function __construct( Planner $planner ) {
		$this->planner = $planner;
	}

	/**
	 * Hook the menu and the script.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the submenu under Media.
	 */
	public function menu(): void {
		$hook       = add_submenu_page( 'upload.php', __( 'Unused Media', 'performant-unused-media' ), __( 'Unused Media', 'performant-unused-media' ), 'manage_options', self::SLUG, array( $this, 'render' ) );
		$this->hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Load the script on our page only.
	 *
	 * @param string $hook Current page's hook suffix.
	 */
	public function enqueue( $hook ): void {
		if ( '' === $this->hook || $hook !== $this->hook ) {
			return;
		}
		if ( self::is_orphans_tab() ) {
			wp_enqueue_script( 'perfum-orphans', plugins_url( 'assets/orphans.js', PERFUM_FILE ), array( 'wp-api-fetch', 'wp-a11y' ), PERFUM_VERSION, true );
			wp_localize_script(
				'perfum-orphans',
				'perfumOrphansText',
				array(
					'done'      => __( 'The file listing is finished.', 'performant-unused-media' ),
					'failedEnd' => __( 'The file listing stopped.', 'performant-unused-media' ),
					'failed'    => __( 'Something went wrong. Try again.', 'performant-unused-media' ),
				)
			);
			return;
		}
		wp_enqueue_script( 'perfum-screen', plugins_url( 'assets/screen.js', PERFUM_FILE ), array( 'wp-api-fetch', 'wp-a11y' ), PERFUM_VERSION, true );
		wp_localize_script( 'perfum-screen', 'perfumText', $this->script_text() );
	}

	/**
	 * Print the page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-unused-media' ), 403 );
		}
		$status = $this->planner->status();
		$last   = $this->planner->last();
		echo '<div class="wrap" id="perfum-screen" data-now="' . (int) time() . '" data-csv-url="' . esc_url( self::csv_url() ) . '"';
		$running = in_array( $status['state'], array( 'running', 'cancelling' ), true );
		/* translators: 1: step number, 2: step count, 3: step name, 4: done, 5: total. */
		printf( ' data-polling="%d" data-step-text="%s" data-stopped-text="%s">', $running ? 1 : 0, esc_attr( __( 'Step %1$d of %2$d: %3$s (%4$d of %5$d)', 'performant-unused-media' ) ), esc_attr__( 'The scan has stopped.', 'performant-unused-media' ) );
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Unused Media', 'performant-unused-media' ) . '</h1><hr class="wp-header-end">';
		echo '<div id="perfum-notice" class="notice notice-error inline" role="alert" hidden></div>';
		if ( isset( $_GET['perfum_saved'] ) && '1' === $_GET['perfum_saved'] ) { // phpcs:ignore WordPress.Security.NonceVerification -- display only.
			echo '<div class="notice notice-success is-dismissible inline"><p>' . esc_html__( 'Saved.', 'performant-unused-media' ) . '</p></div>';
		}

		$missing = Lifecycle::verify();
		if ( $missing || get_option( Lifecycle::ERROR_OPTION ) ) {
			$this->install_error( $missing );
		} elseif ( self::is_orphans_tab() ) {
			$this->orphans( $last );
		} elseif ( $running ) {
			$this->progress( $status );
			$this->schedule_control();
			$this->results( $last, false );
		} elseif ( 'failed' === $status['state'] ) {
			$this->failed( $status );
			$this->schedule_control();
			$this->results( $last, false );
		} elseif ( ! $last ) {
			$this->button_row( __( 'No scan yet. Scan reads your posts, settings and widgets to find which media files are in use. Nothing is changed.', 'performant-unused-media' ), array( '/scan' => __( 'Scan', 'performant-unused-media' ) ) );
			$this->schedule_control();
		} else {
			$this->schedule_control();
			$this->results( $last, 'cancelled' === $status['state'] );
		}
		$this->diagnostics( $missing );
		if ( ! $missing && ! get_option( Lifecycle::ERROR_OPTION ) ) {
			$this->keep_data_form();
		}
		echo '</div>';
	}

	/**
	 * The "No media entry" tab is asked for.
	 */
	private static function is_orphans_tab(): bool {
		return isset( $_GET['tab'] ) && 'orphans' === sanitize_key( wp_unslash( $_GET['tab'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * The "No media entry" view (F9): the views row, then OrphanTable.
	 *
	 * @param array<string,mixed>|null $last Last scan summary, if any.
	 */
	private function orphans( ?array $last ): void {
		if ( $last ) {
			( new ListTable( $last, 'orphans' ) )->show_views();
		} else {
			echo '<ul class="subsubsub"><li>' . ListTable::orphans_link( true ) . '</li></ul><br class="clear">'; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped in ListTable.
		}
		( new OrphanTable() )->render_view();
	}

	/**
	 * "Scan automatically": the interval, a Save button (no save on change) and what the last runs did (F10).
	 */
	private function schedule_control(): void {
		$status = ( new Schedule( $this->planner ) )->status();
		$names  = array(
			'off'    => __( 'Off', 'performant-unused-media' ),
			'daily'  => __( 'Daily', 'performant-unused-media' ),
			'weekly' => __( 'Weekly', 'performant-unused-media' ),
		);
		echo '<p class="perfum-schedule"><label for="perfum-schedule-interval">' . esc_html__( 'Scan automatically', 'performant-unused-media' ) . '</label> ';
		echo '<select id="perfum-schedule-interval">';
		foreach ( $names as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $status['interval'], $value, false ), esc_html( $label ) );
		}
		echo '</select> <button type="button" class="button" id="perfum-schedule-save">' . esc_html__( 'Save', 'performant-unused-media' ) . '</button></p>';
		echo '<div id="perfum-schedule-texts">';
		foreach ( self::schedule_lines( $status ) as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * The sentences under the control, from Schedule::status().
	 *
	 * @param array<string,mixed> $status Schedule status.
	 * @return string[]
	 */
	public static function schedule_lines( array $status ): array {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$last   = (int) $status['last_run'];
		$when   = $last > 0 ? (string) wp_date( $format, $last ) : '';
		$lines  = array();
		if ( 'off' !== $status['interval'] && $status['next_run'] ) {
			/* translators: %s: date and time */
			$lines[] = sprintf( __( 'Next automatic scan: %s.', 'performant-unused-media' ), wp_date( $format, (int) $status['next_run'] ) );
		}
		if ( $last > 0 ) {
			/* translators: %s: date and time */
			$lines[] = sprintf( __( 'Last automatic scan: %s.', 'performant-unused-media' ), $when );
			$why     = array(
				/* translators: %s: date and time */
				'running'        => __( 'The automatic scan on %s did not start because a scan was already running.', 'performant-unused-media' ),
				/* translators: %s: date and time */
				'failed'         => __( 'The automatic scan on %s did not start because the last scan failed. Choose Resume to finish it.', 'performant-unused-media' ),
				/* translators: %s: date and time */
				'tables_missing' => __( "The automatic scan on %s did not start because the plugin's tables are missing.", 'performant-unused-media' ),
			);
			if ( isset( $why[ $status['last_result'] ] ) ) {
				$lines[] = sprintf( $why[ $status['last_result'] ], $when );
			}
		}
		if ( ! empty( $status['overdue'] ) ) {
			/* translators: %s: date and time of the run that did not happen, or "never" */
			$lines[] = sprintf( __( "WordPress's scheduler has not run on this site since %s, so the automatic scan is waiting. Scan still works.", 'performant-unused-media' ), $last > 0 ? $when : __( 'this was set', 'performant-unused-media' ) );
		}
		return $lines;
	}

	/**
	 * The "Keep data" form and the "Saved." notice (SPEC §14, §15 item 5).
	 */
	private function keep_data_form(): void {
		echo '<form method="post" class="perfum-keep-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( Lifecycle::KEEP_ACTION ) . '">';
		wp_nonce_field( Lifecycle::KEEP_ACTION );
		echo '<p><label><input type="checkbox" name="keep_data" value="1"' . checked( Lifecycle::keep_data(), true, false ) . '> ';
		echo esc_html__( "Keep this plugin's data (scan results, holds and the deleted-files record) when the plugin is deleted", 'performant-unused-media' ) . '</label></p>';
		submit_button( __( 'Save', 'performant-unused-media' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Collapsed support block with a copy button (SPEC F8). Nothing is sent anywhere.
	 *
	 * @param string[] $missing Missing table names, already verified.
	 */
	private function diagnostics( array $missing ): void {
		echo '<details class="perfum-diagnostics"><summary>' . esc_html__( 'Diagnostics', 'performant-unused-media' ) . '</summary>';
		echo '<p><textarea id="perfum-diagnostics" class="large-text code" rows="12" readonly>' . esc_textarea( Lifecycle::diagnostics_text( $this->held, $missing ) ) . '</textarea></p></details>';
		echo '<p><button type="button" class="button" id="perfum-copy-diagnostics">' . esc_html__( 'Copy diagnostics', 'performant-unused-media' ) . '</button></p>';
	}

	/**
	 * State 1: tables missing.
	 *
	 * @param string[] $missing Missing table names.
	 */
	private function install_error( array $missing ): void {
		$names = $missing ? implode( ', ', $missing ) : (string) get_option( Lifecycle::ERROR_OPTION );
		echo '<div class="notice notice-error inline"><p>';
		/* translators: %s: table names */
		echo esc_html( sprintf( __( 'Performant Unused Media could not create its database tables: %s. Deactivate and activate the plugin again; if this stays, copy the error into a support topic.', 'performant-unused-media' ), $names ) );
		echo '</p></div>';
	}

	/**
	 * State 2: bar, line and Cancel.
	 *
	 * @param array<string,mixed> $status Planner status.
	 */
	private function progress( array $status ): void {
		/* translators: 1: step number, 2: step count, 3: step name, 4: done, 5: total. */
		$line = sprintf( __( 'Step %1$d of %2$d: %3$s (%4$d of %5$d)', 'performant-unused-media' ), $status['phase_index'], $status['phase_count'], $status['phase_label'], $status['done'], $status['total'] );
		printf( '<p><progress id="perfum-progress" max="%d" value="%d"></progress></p>', absint( max( 1, (int) $status['total'] ) ), absint( $status['done'] ) );
		echo '<p id="perfum-progress-line">' . esc_html( $line ) . '</p>';
		echo '<p><button type="button" class="button" data-perfum-action="/scan/cancel">' . esc_html__( 'Cancel', 'performant-unused-media' ) . '</button></p>';
	}

	/**
	 * State 3: the scan failed.
	 *
	 * @param array<string,mixed> $status Planner status.
	 */
	private function failed( array $status ): void {
		echo '<div class="notice notice-error inline"><p>' . esc_html( (string) $status['error'] ) . '</p><p>' . esc_html__( 'The scan stopped. Resume continues where it stopped.', 'performant-unused-media' ) . '</p></div>';
		$this->button_row(
			'',
			array(
				'/scan/resume' => __( 'Resume', 'performant-unused-media' ),
				'/scan'        => __( 'Scan again', 'performant-unused-media' ),
			)
		);
	}

	/**
	 * A line of text and its buttons; the first button is the primary one.
	 *
	 * @param string               $text    Text.
	 * @param array<string,string> $buttons Route => label.
	 */
	private function button_row( string $text, array $buttons ): void {
		if ( '' !== $text ) {
			echo '<p>' . esc_html( $text ) . '</p>';
		}
		echo '<p>';
		$class = 'button button-primary';
		foreach ( $buttons as $route => $label ) {
			printf( '<button type="button" class="%s" data-perfum-action="%s">%s</button> ', esc_attr( $class ), esc_attr( $route ), esc_html( $label ) );
			$class = 'button';
		}
		echo '</p>';
	}

	/**
	 * States 5 and 6: the last finished scan.
	 *
	 * @param array<string,mixed>|null $last      Last scan summary.
	 * @param bool                     $cancelled The newest scan was cancelled.
	 */
	private function results( ?array $last, bool $cancelled ): void {
		if ( ! $last ) {
			return;
		}
		$when = (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['finished'] );
		if ( $cancelled ) {
			/* translators: %s: date */
			echo '<p>' . esc_html( sprintf( __( 'The last scan was cancelled; these are the results of %s.', 'performant-unused-media' ), $when ) ) . '</p>';
		}
		$counts = (array) $last['counts'];
		/* translators: %s: date and time */
		$this->button_row( sprintf( __( 'Last scan: %s', 'performant-unused-media' ), $when ), array( '/scan' => __( 'Scan again', 'performant-unused-media' ) ) );
		if ( 0 === (int) ( $counts['all'] ?? 0 ) ) {
			echo '<p>' . esc_html__( 'No media files.', 'performant-unused-media' ) . '</p>';
			return;
		}
		$this->cause_box( $last, (int) ( $counts['cant_tell'] ?? 0 ) );
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification
		$tab = isset( ListTable::tabs()[ $tab ] ) ? $tab : 'all';
		if ( 'unused' === $tab ) {
			/* translators: %s: size, e.g. 1.5 MB */
			echo '<p>' . esc_html( sprintf( __( 'Unused files use %s (sizes included).', 'performant-unused-media' ), size_format( (int) ( new \Performant\UnusedMedia\Results\Store() )->unused_bytes( (int) $last['id'] ) ) ) ) . '</p>';
		}
		if ( 'held' === $tab ) {
			$this->released_note( (array) ( $last['released'] ?? array() ) );
		}
		$table = new ListTable( $last, $tab );
		$table->prepare_items();
		$this->held = (int) ( $table->counts()['held'] ?? 0 );
		$table->show_views();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		$table->display();
		echo '</form>';
		if ( 'held' === $tab && Deleter::has_record() ) {
			echo '<p><a href="' . esc_url( self::csv_url() ) . '">' . esc_html__( 'Download the record of deleted files (last 90 days, CSV)', 'performant-unused-media' ) . '</a></p>';
		}
	}

	/**
	 * Link to the CSV of deleted files; a download link carries no header, so the nonce rides in the URL.
	 *
	 * @param int $since Unix time, 0 for the whole record.
	 */
	public static function csv_url( int $since = 0 ): string {
		$args = array( '_wpnonce' => wp_create_nonce( 'wp_rest' ) );
		if ( $since > 0 ) {
			$args['since'] = $since;
		}
		return add_query_arg( $args, rest_url( 'performant-unused-media/v1/deleted.csv' ) );
	}

	/**
	 * Words the script shows: confirmations, progress and results. %1$d, %2$s are filled in by the script.
	 *
	 * @return array<string,string>
	 */
	private function script_text(): array {
		return array(
			/* translators: 1: number of files, 2: their total size, e.g. 3.4 MB */
			'confirmHold'    => __( 'Hold %1$d files (%2$s)? They stay where they are and keep loading. Nothing is deleted.', 'performant-unused-media' ),
			/* translators: %d: number of files */
			'confirmRestore' => __( 'Restore %d files?', 'performant-unused-media' ),
			'selectOne'      => __( 'Select at least one file.', 'performant-unused-media' ),
			/* translators: 1: files done, 2: files in all */
			'holding'        => __( 'Holding %1$d of %2$d…', 'performant-unused-media' ),
			/* translators: 1: files done, 2: files in all */
			'restoring'      => __( 'Restoring %1$d of %2$d…', 'performant-unused-media' ),
			/* translators: %d: number of files */
			'held'           => __( '%d files held.', 'performant-unused-media' ),
			/* translators: %d: number of files */
			'restored'       => __( '%d files restored.', 'performant-unused-media' ),
			/* translators: 1: the error, 2: number of files done before it */
			'failed'         => __( '%1$s %2$d files were done before the error.', 'performant-unused-media' ),
			/* translators: 1: files checked, 2: files in all */
			'checking'       => __( 'Checking %1$d of %2$d files…', 'performant-unused-media' ),
			'notDeleted'     => __( 'Not deleted, and why:', 'performant-unused-media' ),
			'noneDeletable'  => __( 'No file can be deleted.', 'performant-unused-media' ),
			/* translators: 1: number of files, 2: their total size */
			'confirmDelete'  => __( 'Permanently delete %1$d files (%2$s)? Type %1$d to confirm.', 'performant-unused-media' ),
			'cannotUndo'     => __( 'This cannot be undone.', 'performant-unused-media' ),
			'panelLabel'     => __( 'Confirm permanent delete', 'performant-unused-media' ),
			'typeCount'      => __( 'Number of files', 'performant-unused-media' ),
			'deleteButton'   => __( 'Delete permanently', 'performant-unused-media' ),
			'cancel'         => __( 'Cancel', 'performant-unused-media' ),
			/* translators: 1: files done, 2: files in all */
			'deleting'       => __( 'Deleting %1$d of %2$d…', 'performant-unused-media' ),
			/* translators: 1: number of files, 2: their total size */
			'deleted'        => __( 'Deleted %1$d files (%2$s).', 'performant-unused-media' ),
			'downloadCsv'    => __( 'Download the list of deleted files (CSV)', 'performant-unused-media' ),
			/* translators: 1: the error, 2: titles deleted, 3: titles not deleted */
			'deleteStopped'  => __( 'Deletion stopped: %1$s. Deleted: %2$s. Not deleted: %3$s.', 'performant-unused-media' ),
			'copied'         => __( 'Diagnostics copied.', 'performant-unused-media' ),
			'copyFailed'     => __( 'Could not copy. Select the text and copy it.', 'performant-unused-media' ),
			'none'           => __( 'none', 'performant-unused-media' ),
			'saved'          => __( 'Saved.', 'performant-unused-media' ),
		);
	}

	/**
	 * Held tab: files the last scan let go because it found them in use (F4).
	 *
	 * @param array<string,mixed> $released Count and titles from the scan summary.
	 */
	private function released_note( array $released ): void {
		$count  = (int) ( $released['count'] ?? 0 );
		$titles = array_slice( array_map( 'strval', (array) ( $released['titles'] ?? array() ) ), 0, self::SHOWN_UNREADABLE );
		if ( $count < 1 ) {
			return;
		}
		/* translators: 1: number of files, 2: their titles */
		$text = sprintf( _n( '%1$d file left the hold because the last scan found it in use: %2$s', '%1$d files left the hold because the last scan found them in use: %2$s', $count, 'performant-unused-media' ), $count, implode( ', ', $titles ) );
		if ( $count > count( $titles ) ) {
			/* translators: %d: number of files not listed */
			$text .= ' ' . sprintf( __( 'and %d more', 'performant-unused-media' ), $count - count( $titles ) );
		}
		echo '<div class="notice notice-info inline"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Why some files are Can't tell: builders and unreadable places.
	 *
	 * @param array<string,mixed> $last      Last scan summary.
	 * @param int                 $cant_tell Number of Can't tell files.
	 */
	private function cause_box( array $last, int $cant_tell ): void {
		if ( $cant_tell < 1 ) {
			return;
		}
		$lines    = array();
		$builders = (array) ( $last['builders'] ?? array() );
		if ( $builders ) {
			/* translators: %s: page builder names */
			$lines[] = sprintf( __( 'An untested page builder is active (%s), so files not found in use are kept.', 'performant-unused-media' ), implode( ', ', $builders ) );
		}
		$unreadable = (array) ( $last['unreadable'] ?? array() );
		$count      = (int) ( $last['unreadable_count'] ?? count( $unreadable ) );
		if ( $count > 0 ) {
			/* translators: %d: number of places */
			$lines[] = sprintf( _n( '%d place could not be read:', '%d places could not be read:', $count, 'performant-unused-media' ), $count ) . ' ' . implode( ', ', array_map( 'strval', array_slice( $unreadable, 0, self::SHOWN_UNREADABLE ) ) )
				/* translators: %d: number of places not listed */
				. ( $count > self::SHOWN_UNREADABLE ? ' ' . sprintf( __( 'and %d more', 'performant-unused-media' ), $count - self::SHOWN_UNREADABLE ) : '' );
		}
		$url = add_query_arg(
			array(
				'page' => self::SLUG,
				'tab'  => 'cant_tell',
			),
			admin_url( 'upload.php' )
		);
		echo '<div class="notice notice-warning inline"><p>';
		/* translators: %d: number of files */
		echo esc_html( sprintf( _n( '%d file is kept because we cannot tell if it is used.', '%d files are kept because we cannot tell if they are used.', $cant_tell, 'performant-unused-media' ), $cant_tell ) );
		echo '</p>';
		foreach ( $lines as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}
		echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( "Show the Can't tell files", 'performant-unused-media' ) . '</a></p></div>';
	}
}
