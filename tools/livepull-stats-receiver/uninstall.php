<?php
/** Deleting the plugin drops its table and settings. */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery
global $wpdb;
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'livepull_stats' ) );
delete_option( 'lpstats_db_version' );
$lpstats_like = array( $wpdb->esc_like( '_transient_lpstats_' ) . '%', $wpdb->esc_like( '_transient_timeout_lpstats_' ) . '%' );
foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $lpstats_like[0], $lpstats_like[1] ) ) as $lpstats_option ) {
	delete_option( $lpstats_option );
}
