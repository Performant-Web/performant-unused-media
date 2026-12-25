<?php
/**
 * Public functions for other plugins and themes (SPEC §9 Developer API).
 *
 * @package Performant\UnusedMedia
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'perfum_is_used' ) ) {
	/**
	 * Whether the last finished scan found a file in use. Reads the saved result; never scans.
	 *
	 * @param int $attachment_id Media ID.
	 * @return bool|null True when used, false when unused, null when unknown ("Can't tell", not in the
	 *                   last scan, or no scan yet). Null means "don't know, keep it": never delete on null.
	 */
	function perfum_is_used( $attachment_id ) {
		return Performant\UnusedMedia\Api::is_used( (int) $attachment_id );
	}
}
