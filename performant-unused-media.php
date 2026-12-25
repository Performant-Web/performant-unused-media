<?php
/**
 * Plugin Name:       Performant Unused Media
 * Description:       Finds media files nothing on your site uses, shows the proof for each, and holds them for 30 days before anything is deleted.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-unused-media
 *
 * @package Performant\UnusedMedia
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFUM_VERSION', '0.1.0' );
define( 'PERFUM_FILE', __FILE__ );
define( 'PERFUM_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\UnusedMedia\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\UnusedMedia\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\UnusedMedia\Autoloader::register( __DIR__ . '/src' );
require_once __DIR__ . '/src/functions.php';

register_activation_hook( PERFUM_FILE, array( 'Performant\\UnusedMedia\\Lifecycle', 'activate' ) );
register_deactivation_hook( PERFUM_FILE, array( 'Performant\\UnusedMedia\\Lifecycle', 'deactivate' ) );

add_action( 'plugins_loaded', array( Performant\UnusedMedia\Plugin::class, 'boot' ) );
