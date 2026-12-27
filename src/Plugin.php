<?php
/**
 * Plugin entry point.
 *
 * @package Performant\UnusedMedia
 */

namespace Performant\UnusedMedia;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		add_filter( 'debug_information', array( Lifecycle::class, 'debug_information' ) );

		$planner = new Scan\Planner();
		$planner->register();
		( new Scan\Schedule( $planner ) )->register();
		( new Orphans\Finder() )->register();
		( new Api( $planner ) )->register();
		if ( is_admin() ) {
			( new Admin\Screen( $planner ) )->register();
		}
		add_action( Core\Jobs::HOOK, array( Core\Jobs::class, 'run_step' ) );
		if ( Admin\NetworkScreen::enabled() ) {
			( new Admin\NetworkScreen( $planner ) )->register();
		}
		self::register_privacy( $planner );

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfum_loaded' );
	}

	/**
	 * The personal-data exporter and eraser for the deleted-files record (SPEC §13). The Deleter is built only
	 * when core's privacy tools ask for it.
	 *
	 * @param Scan\Planner $planner Planner.
	 */
	private static function register_privacy( Scan\Planner $planner ): void {
		$deleter = static function () use ( $planner ): Hold\Deleter {
			$store = new Results\Store();
			return new Hold\Deleter( new Hold\Holder( new Scan\Index(), $store, $planner ), $store, $planner );
		};
		// Translated when core asks, not at plugins_loaded (too early for translations).
		$name = static fn(): string => __( 'Performant Unused Media: deleted files', 'performant-unused-media' );
		add_filter(
			'wp_privacy_personal_data_exporters',
			static function ( $exporters ) use ( $deleter, $name ) {
				$exporters['performant-unused-media'] = array(
					'exporter_friendly_name' => $name(),
					'callback'               => static fn( string $email, int $page = 1 ): array => $deleter()->export( $email, $page ),
				);
				return $exporters;
			}
		);
		add_filter(
			'wp_privacy_personal_data_erasers',
			static function ( $erasers ) use ( $deleter, $name ) {
				$erasers['performant-unused-media'] = array(
					'eraser_friendly_name' => $name(),
					'callback'             => static fn( string $email, int $page = 1 ): array => $deleter()->erase( $email, $page ),
				);
				return $erasers;
			}
		);
	}
}
