<?php
/**
 * Present only in the GitHub edition. The WordPress.org zip deletes this file at build time,
 * so LivePull_Importer::trusted() has no path that saves unfiltered HTML.
 *
 * @package LivePull
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether the person running a pull or push may save unfiltered HTML.
 */
final class LivePull_Unfiltered {

	/**
	 * True when WordPress lets this user save unfiltered HTML (single-site administrators,
	 * unless DISALLOW_UNFILTERED_HTML is set; super admins on a network).
	 *
	 * @return bool
	 */
	public static function allowed() {
		return current_user_can( 'unfiltered_html' );
	}
}
