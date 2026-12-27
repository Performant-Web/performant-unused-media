<?php
/**
 * Test-only: places a file with no media entry in the current year/month uploads folder, for
 * tests/e2e/orphans.spec.ts. Run with `wp eval-file`; prints the path under uploads. Uses no plugin code.
 *
 * @package Performant\UnusedMedia
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.AlternativeFunctions -- a test-only script.

$perfum_dir = wp_get_upload_dir();
$perfum_sub = gmdate( 'Y/m' );
wp_mkdir_p( $perfum_dir['basedir'] . '/' . $perfum_sub );
$perfum_name = $perfum_sub . '/perfum-orphan-placed.png';
// A sparse 50 MB file: the largest in the list, so it is on the first page whatever else the site has.
$perfum_file = fopen( $perfum_dir['basedir'] . '/' . $perfum_name, 'w' );
ftruncate( $perfum_file, 50 * 1024 * 1024 );
fclose( $perfum_file );
echo $perfum_name; // phpcs:ignore WordPress.Security.EscapeOutput
