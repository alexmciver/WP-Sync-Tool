<?php
// Anonymous usage stats: off by default and silent, on schedules a weekly event, the message
// holds only the allowed fields, off unschedules and sends nothing, a copy never inherits
// another site's choice or ID, and LIVEPULL_DISABLE_STATS forces it off.
require getenv( 'LIVEPULL_TEST_LIB' );
$phase = isset( $args[0] ) ? $args[0] : '';

/** Run $fn while counting (and answering) every outgoing HTTP request. Returns the requests. */
function t_stats_capture( callable $fn ) {
	$calls  = array();
	$filter = function ( $pre, $args, $url ) use ( &$calls ) {
		$calls[] = array( 'url' => $url, 'args' => $args );
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	add_filter( 'pre_http_request', $filter, 10, 3 );
	$fn();
	remove_filter( 'pre_http_request', $filter, 10 );
	return $calls;
}

/** Call a private LivePull_Admin method and return what it printed. */
function t_stats_admin_html( $method, array $args = array() ) {
	require_once dirname( LIVEPULL_FILE ) . '/includes/class-admin.php';
	$m = new ReflectionMethod( 'LivePull_Admin', $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	ob_start();
	$m->invokeArgs( null, $args );
	return ob_get_clean();
}

/** Submit the Tools → LivePull form that saves the stats choice; returns the redirect address. */
function t_stats_post( $choice ) {
	require_once dirname( LIVEPULL_FILE ) . '/includes/class-admin.php';
	$_POST = $_REQUEST = array( 'do' => 'stats', 'stats' => $choice, 'from' => 'settings', '_wpnonce' => wp_create_nonce( 'livepull_save' ), '_wp_http_referer' => '/wp-admin/' );
	$hook  = function ( $location ) {
		throw new Exception( $location );
	};
	add_filter( 'wp_redirect', $hook, 0 ); // Before WP-CLI's own redirect filter blanks the address.
	$to = '';
	try {
		LivePull_Admin::save();
	} catch ( Exception $e ) {
		$to = $e->getMessage();
	}
	remove_filter( 'wp_redirect', $hook, 0 );
	$_POST = $_REQUEST = array();
	return $to;
}

$allowed = array( 'site_id', 'livepull', 'edition', 'wp', 'php', 'role', 'pull', 'push', 'full_copy' );

if ( 'create' === $phase ) { // On live: switch stats on, so the copy test below has something to (not) inherit.
	update_option( 'livepull_role', 'live', false ); // As chosen on Tools → LivePull ("This is the live site").
	LivePull_Stats::set( true );
	t_save( 'stats_live', array( 'id' => LivePull_Stats::site_id() ) );
	$p = LivePull_Stats::payload();
	t_eq( $p['role'], 'live', 'live reports role live' );
	t_eq( $p['pull'], true, 'live reports that it serves pulls' );
	t_eq( $p['push'], false, 'live reports pushes not set up' );
}

if ( 'verify' === $phase ) {
	wp_set_current_user( 1 ); // The administrator.
	// ---- Off by default: nothing is stored, scheduled or sent.
	t_eq( get_option( LivePull_Stats::ON, 'unset' ), 'unset', 'stats option does not exist before anyone chooses' );
	t_ok( ! LivePull_Stats::enabled(), 'stats are off by default' );
	t_ok( ! wp_next_scheduled( LivePull_Stats::HOOK ), 'off by default: no event is scheduled' );
	$calls = t_stats_capture( function () {
		LivePull_Stats::ensure();
		t_ok( false === LivePull_Stats::send(), 'off by default: send() does nothing' );
		do_action( LivePull_Stats::HOOK ); // What wp-cron would do.
	} );
	t_eq( count( $calls ), 0, 'off by default: no HTTP request is made' );

	// ---- The question: shown to administrators only, once.
	t_ok( false !== strpos( t_stats_admin_html( 'render_stats_card', array( 'settings' ) ), 'name="stats" value="on"' ), 'the setting is shown in Settings' );
	t_ok( ! preg_match( '/value="on"\s+checked/', t_stats_admin_html( 'render_stats_card', array( 'settings' ) ) ), 'the setting is unticked by default' );
	ob_start();
	LivePull_Stats::maybe_ask();
	$ask = ob_get_clean();
	t_ok( false !== strpos( $ask, 'Yes, share anonymous usage stats' ) && false !== strpos( $ask, 'No thanks' ), 'administrators are asked once' );
	t_ok( false !== strpos( $ask, 'never sends your site address' ), 'the question says in one sentence what is and is not sent' );
	$admin = get_current_user_id();
	wp_set_current_user( 0 );
	ob_start();
	LivePull_Stats::maybe_ask();
	t_eq( ob_get_clean(), '', 'people who are not administrators are never asked' );
	wp_set_current_user( $admin );

	// ---- "No thanks" is remembered, sends nothing, and the question goes away.
	$to = t_stats_post( 'off' );
	t_ok( false !== strpos( $to, 'stats_off' ), 'No thanks: redirects back with a message' );
	t_ok( ! LivePull_Stats::enabled() && ! wp_next_scheduled( LivePull_Stats::HOOK ), 'No thanks: stays off, nothing scheduled' );
	ob_start();
	LivePull_Stats::maybe_ask();
	t_eq( ob_get_clean(), '', 'No thanks: not asked again' );

	// ---- On: schedules.
	$to = t_stats_post( 'on' );
	t_ok( false !== strpos( $to, 'stats_on' ), 'ticking the setting redirects back with a message' );
	t_ok( LivePull_Stats::enabled(), 'on: enabled' );
	t_eq( wp_get_schedule( LivePull_Stats::HOOK ), 'weekly', 'on: a weekly event is scheduled' );
	t_ok( (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) get_option( LivePull_Stats::ID ) ), 'on: a random version 4 UUID is stored' );
	$id = LivePull_Stats::site_id();
	t_eq( LivePull_Stats::site_id(), $id, 'the site ID is made once and kept' );
	t_ok( (bool) preg_match( '/value="on"\s+checked/', t_stats_admin_html( 'render_stats_card', array( 'settings' ) ) ), 'on: the setting shows ticked' );
	t_save( 'stats_local', array( 'id' => $id ) );

	// ---- The message: allowed fields only, no address, no email.
	$p = LivePull_Stats::payload();
	$k = array_keys( $p );
	sort( $k );
	$want = $allowed;
	sort( $want );
	t_eq( $k, $want, 'payload has exactly the allowed fields' );
	t_eq( $p['livepull'], LivePull_Config::VERSION, 'payload: LivePull version' );
	t_eq( $p['edition'], 'github', 'payload: edition (the GitHub build has the updater)' );
	t_eq( $p['wp'], get_bloginfo( 'version' ), 'payload: WordPress version' );
	t_ok( (bool) preg_match( '/^\d+\.\d+\.\d+$/', $p['php'] ), 'payload: PHP version as major.minor.patch' );
	t_eq( $p['role'], 'local', 'payload: role (a connected copy is local)' );
	t_ok( is_bool( $p['pull'] ) && is_bool( $p['push'] ) && is_bool( $p['full_copy'] ), 'payload: pull, push and full_copy are booleans' );
	t_eq( $p['pull'], true, 'payload: a copy connected to live can pull' );
	t_eq( $p['site_id'], $id, 'payload: the stored random ID' );
	$json = wp_json_encode( $p );
	$host = wp_parse_url( home_url(), PHP_URL_HOST );
	t_ok( false === stripos( $json, (string) $host ) && false === stripos( $json, 'localhost' ) && false === strpos( $json, (string) get_option( 'admin_email' ) ) && false === strpos( $json, '@' ), 'payload holds no site address and no email' );

	// ---- Sending: https only, background, short, no site address in any header.
	$calls = t_stats_capture( function () {
		t_ok( true === LivePull_Stats::send(), 'on: send() sends' );
	} );
	t_eq( count( $calls ), 1, 'on: exactly one request' );
	if ( $calls ) {
		$a = $calls[0]['args'];
		t_ok( 0 === strpos( $calls[0]['url'], 'https://alexmwebdesign.co.uk/wp-json/livepull-stats/v1/ping' ), 'sent to the default https endpoint' );
		t_eq( $a['method'], 'POST', 'sent as a POST' );
		t_ok( false === $a['blocking'], 'sent in the background (non-blocking)' );
		t_ok( $a['timeout'] <= 5, 'short timeout' );
		t_ok( ! empty( $a['sslverify'] ), 'certificate is verified' );
		t_eq( $a['user-agent'], 'LivePull/' . LivePull_Config::VERSION, 'User-Agent carries no site address' );
		t_ok( empty( $a['cookies'] ) && ! isset( $a['headers']['Referer'] ) && ! isset( $a['headers']['Authorization'] ), 'no cookies, referrer or credentials' );
		$sent = json_decode( $a['body'], true );
		t_eq( $sent, $p, 'the body is exactly the payload' );
		t_ok( false === stripos( wp_json_encode( $a ), (string) $host ), 'no part of the request holds the site address' );
	}
	t_ok( LivePull_Stats::last_sent() > time() - 60, 'the time of the last message is noted' );

	// ---- Only https addresses are used.
	foreach ( array( 'http://example.com/ping', 'ftp://example.com/x', '//example.com/x', 'https://user:pw@example.com/x', '', 'not a url' ) as $bad ) {
		$f = function () use ( $bad ) {
			return $bad;
		};
		add_filter( 'livepull_stats_endpoint', $f );
		$calls = t_stats_capture( function () {
			LivePull_Stats::send();
		} );
		remove_filter( 'livepull_stats_endpoint', $f );
		t_eq( count( $calls ), 0, 'nothing is sent to "' . $bad . '"' );
	}
	$f = function () {
		return 'https://stats.example.org/in';
	};
	add_filter( 'livepull_stats_endpoint', $f );
	$calls = t_stats_capture( function () {
		LivePull_Stats::send();
	} );
	remove_filter( 'livepull_stats_endpoint', $f );
	t_eq( $calls ? $calls[0]['url'] : '', 'https://stats.example.org/in', 'the endpoint can be changed with a filter' );

	// ---- The terminal command.
	$out = WP_CLI::runcommand( 'livepull stats status', array( 'return' => true ) );
	wp_cache_flush(); // The command ran in its own process.
	t_ok( false !== strpos( $out, 'Usage stats: on' ) && false !== strpos( $out, $id ), 'wp livepull stats status shows the choice and the message' );
	$out = WP_CLI::runcommand( 'livepull stats off', array( 'return' => true ) );
	wp_cache_flush();
	t_ok( false !== strpos( $out, 'Usage stats: off' ) && ! LivePull_Stats::enabled(), 'wp livepull stats off switches it off' );
	t_ok( ! wp_next_scheduled( LivePull_Stats::HOOK ), 'wp livepull stats off removes the event' );
	$out = WP_CLI::runcommand( 'livepull stats on', array( 'return' => true ) );
	wp_cache_flush();
	t_ok( false !== strpos( $out, 'Usage stats: on' ) && LivePull_Stats::enabled() && wp_next_scheduled( LivePull_Stats::HOOK ), 'wp livepull stats on switches it on and schedules' );

	// ---- Off again: unscheduled, silent, ID kept.
	t_stats_post( 'off' );
	t_ok( ! LivePull_Stats::enabled(), 'off: not enabled' );
	t_ok( ! wp_next_scheduled( LivePull_Stats::HOOK ), 'off: the event is removed' );
	$calls = t_stats_capture( function () {
		t_ok( false === LivePull_Stats::send(), 'off: send() does nothing' );
		do_action( LivePull_Stats::HOOK );
	} );
	t_eq( count( $calls ), 0, 'off: no HTTP request is made' );
	t_eq( LivePull_Stats::site_id(), $id, 'off: the random ID is kept for next time' );

	// ---- A stray event left behind by a copy or restore is removed while off.
	wp_schedule_event( time() + 3600, 'weekly', LivePull_Stats::HOOK );
	LivePull_Stats::ensure();
	t_ok( ! wp_next_scheduled( LivePull_Stats::HOOK ), 'off: a stray scheduled event is removed' );

	// ---- Leave it ON for the Copy everything check (verify_full), then test the wp-config switch.
	LivePull_Stats::set( true );
	define( 'LIVEPULL_DISABLE_STATS', true );
	t_ok( ! LivePull_Stats::enabled(), 'LIVEPULL_DISABLE_STATS: forced off although ticked' );
	$calls = t_stats_capture( function () {
		t_ok( false === LivePull_Stats::send(), 'LIVEPULL_DISABLE_STATS: send() does nothing' );
		LivePull_Stats::ensure();
	} );
	t_eq( count( $calls ), 0, 'LIVEPULL_DISABLE_STATS: no HTTP request is made' );
	t_ok( ! wp_next_scheduled( LivePull_Stats::HOOK ), 'LIVEPULL_DISABLE_STATS: the event is removed' );
	t_ok( false !== strpos( t_stats_admin_html( 'render_stats_card', array( 'settings' ) ), 'LIVEPULL_DISABLE_STATS' ), 'LIVEPULL_DISABLE_STATS: Settings says why it is off' );
	ob_start();
	LivePull_Stats::maybe_ask();
	t_eq( ob_get_clean(), '', 'LIVEPULL_DISABLE_STATS: the question is not shown' );
	t_stats_post( 'on' );
	t_ok( ! LivePull_Stats::enabled(), 'LIVEPULL_DISABLE_STATS: the form cannot switch it on' );
	t_eq( get_option( LivePull_Stats::ON ), '1', 'LIVEPULL_DISABLE_STATS: the saved choice is left alone' );
	LivePull_Stats::ensure();
	t_ok( ! wp_next_scheduled( LivePull_Stats::HOOK ), 'LIVEPULL_DISABLE_STATS: still nothing scheduled' );
}

if ( 'verify_full' === $phase ) { // Local after Copy everything from live (live had stats on).
	$live  = t_load( 'stats_live' );
	$local = t_load( 'stats_local' );
	t_ok( LivePull_Stats::enabled(), 'copy: this site keeps its own choice (on)' );
	t_eq( LivePull_Stats::site_id(), $local['id'], 'copy: this site keeps its own random ID' );
	t_ok( LivePull_Stats::site_id() !== $live['id'], "copy: live's random ID is never taken over" );
	LivePull_Stats::ensure();
	t_ok( (bool) wp_next_scheduled( LivePull_Stats::HOOK ), 'copy: the weekly event is back after the copy replaced the schedule' );
	// A copy of a site that had stats on, onto a site that never chose, must not start sending.
	global $wpdb;
	foreach ( array( LivePull_Stats::ON, LivePull_Stats::ID, LivePull_Stats::ASKED ) as $o ) {
		delete_option( $o );
	}
	update_option( LivePull_Stats::ON, '1', false ); // What a copied database from live would hold…
	update_option( LivePull_Stats::ID, $live['id'], false );
	LivePull_Stats::forget(); // …and what clone detection does with it.
	t_ok( ! LivePull_Stats::enabled() && false === get_option( LivePull_Stats::ID ) && ! wp_next_scheduled( LivePull_Stats::HOOK ), 'a database copied from another site starts with stats off and no ID' );
}
