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

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfum_loaded' );
	}
}
