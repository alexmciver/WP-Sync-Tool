<?php
/**
 * Tests for the receiver plugin. Run on a WordPress site with the plugin active (a test site,
 * not a live one: it empties the stats table):
 *
 *     wp eval-file tools/livepull-stats-receiver/tests/receiver-test.php
 *
 * Prints PASS/FAIL lines and exits non-zero if anything failed.
 */
if ( ! class_exists( 'LPStats_Store' ) ) {
	fwrite( STDERR, "Activate the LivePull Stats Receiver plugin first.\n" ); // phpcs:ignore
	exit( 1 );
}
global $wpdb;
$fails = 0;
function lpt_ok( $cond, $msg ) {
	global $fails;
	echo ( $cond ? 'PASS' : 'FAIL' ) . ': ' . $msg . "\n";
	if ( ! $cond ) {
		++$fails;
	}
	return (bool) $cond;
}
function lpt_post( $payload, $raw = null ) {
	$req = new WP_REST_Request( 'POST', '/livepull-stats/v1/ping' );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( null === $raw ? wp_json_encode( $payload ) : $raw );
	$res = rest_do_request( $req );
	return $res->get_status();
}
function lpt_good( array $over = array() ) {
	return array_merge(
		array(
			'site_id'   => wp_generate_uuid4(),
			'livepull'  => '1.5.0',
			'edition'   => 'github',
			'wp'        => '6.9.1',
			'php'       => '8.3.12',
			'role'      => 'live',
			'pull'      => true,
			'push'      => false,
			'full_copy' => false,
		),
		$over
	);
}
function lpt_reset() {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', LPStats_Store::table() ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_lpstats_' ) . '%', $wpdb->esc_like( '_transient_timeout_lpstats_' ) . '%' ) );
	wp_cache_flush();
}
function lpt_count() {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', LPStats_Store::table() ) );
}

lpt_reset();

// ---- The route exists, is POST only.
$routes = rest_get_server()->get_routes();
lpt_ok( isset( $routes['/livepull-stats/v1/ping'] ), 'route /livepull-stats/v1/ping is registered' );
$res = rest_do_request( new WP_REST_Request( 'GET', '/livepull-stats/v1/ping' ) );
lpt_ok( 405 === $res->get_status() || 404 === $res->get_status(), 'GET is refused (' . $res->get_status() . ')' );

// ---- A good message is stored, once.
$p = lpt_good();
lpt_ok( 200 === lpt_post( $p ), 'a valid message is accepted' );
lpt_ok( 1 === lpt_count(), 'one row stored' );
$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE uuid = %s', LPStats_Store::table(), $p['site_id'] ), ARRAY_A );
lpt_ok( $row && '1.5.0' === $row['livepull'] && 'github' === $row['edition'] && '6.9.1' === $row['wp'] && '8.3.12' === $row['php'] && 'live' === $row['role'] && '1' === $row['pull'] && '0' === $row['push'], 'the fields are stored as sent' );
lpt_ok( $row['first_seen'] === $row['last_seen'] && abs( strtotime( $row['first_seen'] . ' UTC' ) - time() ) < 30, 'first_seen and last_seen are set to now (UTC)' );
$cols = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', LPStats_Store::table() ) );
lpt_ok( ! preg_grep( '/ip|agent|url|host|email|ua$/i', $cols ), 'the table has no column for an address, IP, user agent or email (' . implode( ',', $cols ) . ')' );

// ---- One accepted message per site every six hours.
lpt_ok( 429 === lpt_post( $p ), 'a second message from the same site is rate limited' );
lpt_ok( 1 === lpt_count(), 'still one row' );

// ---- After the window: updated in place, first_seen kept.
delete_transient( 'lpstats_seen_' . md5( $p['site_id'] ) );
$wpdb->update( LPStats_Store::table(), array( 'first_seen' => '2026-01-01 00:00:00', 'last_seen' => '2026-01-01 00:00:00' ), array( 'uuid' => $p['site_id'] ) );
lpt_ok( 200 === lpt_post( array_merge( $p, array( 'livepull' => '1.5.1', 'php' => '8.4.0', 'role' => 'local', 'push' => true ) ) ), 'the same site can report again later' );
$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE uuid = %s', LPStats_Store::table(), $p['site_id'] ), ARRAY_A );
lpt_ok( 1 === lpt_count() && '1.5.1' === $row['livepull'] && '8.4.0' === $row['php'] && 'local' === $row['role'] && '1' === $row['push'], 'one row per site: updated in place' );
lpt_ok( '2026-01-01 00:00:00' === $row['first_seen'] && $row['last_seen'] > '2026-12-01', 'first_seen is kept, last_seen moves' );

// ---- Strict validation.
$bad = array(
	'missing site_id'          => function ( $g ) { unset( $g['site_id'] ); return $g; },
	'missing livepull'         => function ( $g ) { unset( $g['livepull'] ); return $g; },
	'missing pull'             => function ( $g ) { unset( $g['pull'] ); return $g; },
	'uppercase uuid'           => function ( $g ) { $g['site_id'] = strtoupper( $g['site_id'] ); return $g; },
	'not a v4 uuid'            => function ( $g ) { $g['site_id'] = '123e4567-e89b-12d3-a456-426614174000'; return $g; },
	'site address as the id'   => function ( $g ) { $g['site_id'] = 'https://example.com'; return $g; },
	'url in version'           => function ( $g ) { $g['livepull'] = 'http://evil.example'; return $g; },
	'script in wp'             => function ( $g ) { $g['wp'] = '<script>alert(1)</script>'; return $g; },
	'sql in php'               => function ( $g ) { $g['php'] = "8.3'; DROP TABLE x;--"; return $g; },
	'long version'             => function ( $g ) { $g['wp'] = str_repeat( '1', 100 ); return $g; },
	'unknown edition'          => function ( $g ) { $g['edition'] = 'nulled'; return $g; },
	'unknown role'             => function ( $g ) { $g['role'] = 'staging'; return $g; },
	'string instead of bool'   => function ( $g ) { $g['pull'] = 'true'; return $g; },
	'number instead of bool'   => function ( $g ) { $g['push'] = 1; return $g; },
	'array instead of string'  => function ( $g ) { $g['wp'] = array( '6.9' ); return $g; },
	'null field'               => function ( $g ) { $g['php'] = null; return $g; },
);
foreach ( $bad as $name => $mutate ) {
	$before = lpt_count();
	lpt_ok( 400 === lpt_post( $mutate( lpt_good() ) ) && lpt_count() === $before, "rejected, nothing stored: $name" );
}
lpt_ok( 400 === lpt_post( null, 'not json' ) && 400 === lpt_post( null, '' ) && 400 === lpt_post( null, '[1,2,3]' ) && 400 === lpt_post( null, '"text"' ) && 400 === lpt_post( null, '{}' ), 'rejected: not JSON, empty, a list, text, an empty object' );
lpt_ok( 400 === lpt_post( null, '{"a":{"b":{"c":{"d":{"e":1}}}}}' ), 'rejected: deeply nested JSON' );
lpt_ok( 413 === lpt_post( null, wp_json_encode( array_merge( lpt_good(), array( 'padding' => str_repeat( 'x', 3000 ) ) ) ) ), 'an oversized body is rejected (413)' );

// ---- Unknown fields are dropped, never stored.
$extra = lpt_good( array( 'site_url' => 'https://client.example', 'admin_email' => 'a@b.example', 'ip' => '203.0.113.9' ) );
lpt_ok( 200 === lpt_post( $extra ), 'unknown fields do not stop a valid message' );
$dump = wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', LPStats_Store::table() ), ARRAY_A ) );
lpt_ok( false === strpos( $dump, 'client.example' ) && false === strpos( $dump, 'a@b.example' ) && false === strpos( $dump, '203.0.113.9' ), 'unknown fields (address, email, IP) are not stored anywhere' );

// ---- Server variables are never read.
lpt_reset();
$_SERVER['REMOTE_ADDR']     = '198.51.100.77';
$_SERVER['HTTP_USER_AGENT'] = 'UA-MARKER-12345';
lpt_post( lpt_good() );
$dump = wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', LPStats_Store::table() ), ARRAY_A ) ) . wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s', $wpdb->options, '%lpstats%' ), ARRAY_A ) );
lpt_ok( false === strpos( $dump, '198.51.100.77' ) && false === strpos( $dump, 'UA-MARKER-12345' ), 'the IP address and user agent are not stored' );

// ---- New-ID cap per hour (known sites keep updating).
lpt_reset();
$known = lpt_good();
lpt_post( $known );
set_transient( 'lpstats_new_' . gmdate( 'YmdH' ), LPStats_Rest::NEW_PER_HR, HOUR_IN_SECONDS );
lpt_ok( 429 === lpt_post( lpt_good() ), 'past the hourly cap, brand-new IDs are refused (429)' );
delete_transient( 'lpstats_seen_' . md5( $known['site_id'] ) );
lpt_ok( 200 === lpt_post( $known ), 'but a known site can still report' );

// ---- Numbers for the admin page.
lpt_reset();
$t = LPStats_Store::table();
$mk = function ( $over, $first_days_ago, $last_days_ago ) use ( $wpdb, $t ) {
	$g = lpt_good( $over );
	$wpdb->insert(
		$t,
		array(
			'uuid' => $g['site_id'], 'livepull' => $g['livepull'], 'edition' => $g['edition'], 'wp' => $g['wp'], 'php' => $g['php'], 'role' => $g['role'],
			'pull' => (int) $g['pull'], 'push' => (int) $g['push'], 'full_copy' => (int) $g['full_copy'],
			'first_seen' => gmdate( 'Y-m-d H:i:s', time() - $first_days_ago * DAY_IN_SECONDS - 60 ), 'last_seen' => gmdate( 'Y-m-d H:i:s', time() - $last_days_ago * DAY_IN_SECONDS - 60 ),
		)
	);
};
$mk( array( 'livepull' => '1.5.0', 'wp' => '6.9.1', 'php' => '8.3.12', 'role' => 'live', 'push' => true ), 2, 1 );    // New, active.
$mk( array( 'livepull' => '1.5.0', 'wp' => '6.9', 'php' => '8.3.1', 'role' => 'local' ), 10, 3 );                    // Last week, active.
$mk( array( 'livepull' => '1.4.2', 'wp' => '6.8.2', 'php' => '8.2.20', 'role' => 'local', 'edition' => 'wordpress-org' ), 30, 13 ); // Active (13 days).
$mk( array( 'livepull' => '1.4.2', 'wp' => '6.8.2', 'php' => '8.2.20', 'role' => 'live' ), 60, 20 );                // Quiet: not active.
$mk( array( 'livepull' => '1.4.1', 'wp' => '6.7', 'php' => '7.4.33', 'role' => 'live' ), 200, 150 );                // Gone quiet long ago.
$tot = LPStats_Store::totals();
lpt_ok( 3 === $tot['active'] && 5 === $tot['total'] && 1 === $tot['new_week'], 'totals: 3 active (14 days), 5 ever, 1 new in 7 days (' . wp_json_encode( $tot ) . ')' );
lpt_ok( array( '1.5.0' => 2, '1.4.2' => 1 ) === LPStats_Store::breakdown( 'livepull' ), 'breakdown by LivePull version counts active sites only' );
lpt_ok( array( '6.9' => 2, '6.8' => 1 ) === LPStats_Store::breakdown( 'wp' ), 'breakdown by WordPress version groups by major.minor' );
lpt_ok( array( '8.3' => 2, '8.2' => 1 ) === LPStats_Store::breakdown( 'php' ), 'breakdown by PHP version groups by major.minor' );
lpt_ok( array( 'local' => 2, 'live' => 1 ) === LPStats_Store::breakdown( 'role' ), 'breakdown by role' );
lpt_ok( array( 'github' => 2, 'wordpress-org' => 1 ) === LPStats_Store::breakdown( 'edition' ), 'breakdown by edition' );
lpt_ok( array() === LPStats_Store::breakdown( 'uuid; DROP TABLE x' ), 'an unknown breakdown column returns nothing' );
lpt_ok( 1 === LPStats_Store::features()['push'] && 3 === LPStats_Store::features()['pull'], 'feature counts' );
$weeks = LPStats_Store::new_per_week( 12 );
lpt_ok( 12 === count( $weeks ) && 1 === $weeks[0]['count'] && 1 === $weeks[1]['count'] && 0 === $weeks[2]['count'], 'new sites per week: this week 1, last week 1, the week before 0' );
lpt_ok( 5 === array_sum( wp_list_pluck( LPStats_Store::new_per_week( 40 ), 'count' ) ), 'new sites per week adds up to all sites in range' );

// ---- The admin page renders.
require_once dirname( LPSTATS_FILE ) . '/includes/class-admin.php'; // Loaded only in wp-admin.
wp_set_current_user( 1 );
ob_start();
LPStats_Admin::render();
$html = ob_get_clean();
lpt_ok( false !== strpos( $html, 'active sites' ) && false !== strpos( $html, 'LivePull version' ) && false !== strpos( $html, 'New sites per week' ), 'the admin page renders its sections' );
wp_set_current_user( 0 );
ob_start();
LPStats_Admin::render();
lpt_ok( '' === ob_get_clean(), 'the admin page shows nothing to anyone but an administrator' );

lpt_reset();
echo $fails ? "\n$fails FAILED\n" : "\nAll passed\n";
exit( $fails ? 1 : 0 );
