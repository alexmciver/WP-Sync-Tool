<?php
/**
 * Not included in the WordPress.org build, so LivePull_Importer::trusted() is always false there.
 *
 * @package LivePull
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether the person running a pull or push may save unfiltered HTML.
 */
final class LivePull_Unfiltered {

	/**
	 * Can this user save unfiltered HTML?
	 *
	 * @return bool
	 */
	public static function allowed() {
		return current_user_can( 'unfiltered_html' );
	}
}
