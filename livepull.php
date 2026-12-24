<?php
/**
 * Plugin Name:       LivePull
 * Plugin URI:        https://github.com/alexmciver/WP-Sync-Tool
 * Description:       Pull the content your client adds or edits on the live site into your local copy, without overwriting your own work. Install on both sites, then open LivePull in the admin sidebar (or run `wp livepull` in the terminal).
 * Version:           1.6.1.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Alex McIver
 * Author URI:        https://alexmwebdesign.co.uk
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       livepull
 * Update URI:        https://github.com/alexmciver/WP-Sync-Tool
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'LIVEPULL_FILE' ) ) {
	return; // Already loaded (e.g. installed both as a plugin and a must-use plugin).
}
define( 'LIVEPULL_FILE', __FILE__ );

$livepull_dir = __DIR__ . '/includes/';

// Settings in wp-config.php written for the plugin's earlier name (WP Sync) keep working.
foreach ( array( 'SECRET', 'REMOTE', 'REMOTE_SECRET', 'REMOTE_BASIC_AUTH', 'ALLOW_FULL_COPY', 'BACKUP_DIR', 'DEFAULT_AUTHOR', 'EXCLUDE_POST_TYPES', 'EXCLUDE_TAXONOMIES', 'LOG_DAYS', 'PAGE_SIZE', 'PULL_MENUS', 'PULL_OPTIONS', 'SSL_VERIFY', 'AUTO_UPDATE', 'DISABLE_UPDATER' ) as $livepull_const ) {
	if ( defined( 'WPSYNC_' . $livepull_const ) && ! defined( 'LIVEPULL_' . $livepull_const ) ) {
		define( 'LIVEPULL_' . $livepull_const, constant( 'WPSYNC_' . $livepull_const ) );
	}
}

require_once $livepull_dir . 'class-migrate.php';
if ( LivePull_Migrate::old_plugin_active() ) {
	// The old "WP Sync" plugin is still switched on: don't run both, just say what to do.
	add_action( 'admin_notices', array( 'LivePull_Migrate', 'notice' ) );
	return;
}
LivePull_Migrate::maybe_run();

foreach ( array( 'config', 'schema', 'ids', 'logger', 'refs', 'exporter', 'rest', 'client', 'importer', 'backup', 'history', 'puller', 'full', 'health', 'schedule', 'push', 'pusher', 'stats', 'plugins', 'activity', 'undo', 'quiet' ) as $livepull_file ) {
	require_once $livepull_dir . 'class-' . $livepull_file . '.php';
}
// Self-updates from GitHub: only in the GitHub download (the WordPress.org version is updated by WordPress.org).
if ( file_exists( $livepull_dir . 'class-updater.php' ) ) {
	require_once $livepull_dir . 'class-updater.php';
	LivePull_Updater::init();
}
// Unfiltered HTML during a pull: only in the GitHub download. The WordPress.org zip omits this
// file, so trusted() is always false and every save goes through wp_kses_post().
if ( file_exists( $livepull_dir . 'class-unfiltered.php' ) ) {
	require_once $livepull_dir . 'class-unfiltered.php';
}
// Plugin files from live (premium and custom plugins): only in the GitHub download. In the
// WordPress.org version those plugins are listed on the Plugins tab but updated by hand.
if ( file_exists( $livepull_dir . 'class-plugin-files.php' ) ) {
	require_once $livepull_dir . 'class-plugin-files.php';
}

LivePull_Logger::init();
LivePull_Activity::init();
LivePull_Quiet::init();
LivePull_Rest::init();
LivePull_Push::init();
add_action( 'init', array( 'LivePull_Config', 'maybe_install' ), 1 );
add_action( 'init', array( 'LivePull_Config', 'schedule' ), 20 );
add_action( 'livepull_daily', array( 'LivePull_Config', 'daily' ) );
// Deleting a second copy of LivePull from the Plugins screen must not run that copy's clean-up,
// which would wipe this copy's IDs, history and settings (they share the same database).
add_action( 'pre_uninstall_plugin', array( 'LivePull_Config', 'protect_from_other_copy' ), 10, 1 );
LivePull_Schedule::init();
LivePull_Stats::init();
register_activation_hook( __FILE__, array( 'LivePull_Config', 'install' ) );
// The weekly usage-stats job (if stats were switched on) is cleared on deactivation; it is set up
// again on the next page load after reactivation if stats are still on.
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'livepull_stats_ping' );
	}
);
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=livepull' ) ) . '">Open LivePull</a>' );
	return $links;
} );

if ( is_admin() ) {
	require_once $livepull_dir . 'class-admin.php';
	require_once $livepull_dir . 'class-changelog.php';
	LivePull_Admin::init();
	LivePull_Changelog::init();
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once $livepull_dir . 'class-cli.php';
	WP_CLI::add_command( 'livepull', 'LivePull_CLI' );
}
