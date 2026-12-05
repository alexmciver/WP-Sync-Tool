<?php
/**
 * Plugin Name:       LivePull Stats Receiver
 * Plugin URI:        https://github.com/alexmciver/WP-Sync-Tool/tree/main/tools/livepull-stats-receiver
 * Description:       Receives the optional, anonymous usage stats that LivePull sites send (a random site ID and a few version numbers), counts them, and shows them under Tools → LivePull Stats. Stores no IP addresses, user agents, site addresses or emails.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Alex McIver
 * Author URI:        https://alexmwebdesign.co.uk
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       livepull-stats-receiver
 *
 * This is for the person who runs the receiving site (the LivePull author). It is not part of
 * the LivePull plugin or its download.
 */

defined( 'ABSPATH' ) || exit;

define( 'LPSTATS_FILE', __FILE__ );
define( 'LPSTATS_VERSION', '1.0.0' );

require_once __DIR__ . '/includes/class-store.php';
require_once __DIR__ . '/includes/class-rest.php';

LPStats_Rest::init();
add_action( 'init', array( 'LPStats_Store', 'maybe_install' ) );
register_activation_hook( __FILE__, array( 'LPStats_Store', 'install' ) );

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-admin.php';
	LPStats_Admin::init();
}
