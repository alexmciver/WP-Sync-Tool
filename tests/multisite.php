<?php
// Steps for tests/multisite.sh: run on a network site or on the single site copied from it.
require getenv( 'LIVEPULL_TEST_LIB' );
global $wpdb;
$phase = isset( $args[0] ) ? $args[0] : '';
$site  = isset( $args[1] ) ? $args[1] : '';
$names = array( '/' => 'main', '/two/' => 'two', '/three/' => 'three' );

if ( 'people' === $phase ) {
	// Who belongs where. netadmin (super admin) only has a role on the sites it made.
	$add = function ( $login, array $roles ) {
		$id = wp_insert_user( array( 'user_login' => $login, 'user_pass' => 'pass-' . $login, 'user_email' => $login . '@example.com', 'display_name' => ucfirst( $login ) ) );
		foreach ( get_sites() as $s ) {
			remove_user_from_blog( $id, $s->blog_id );
			if ( isset( $roles[ $s->path ] ) ) {
				add_user_to_blog( $s->blog_id, $id, $roles[ $s->path ] );
			}
		}
		return $id;
	};
	$add( 'main-editor', array( '/' => 'editor' ) );
	$add( 'two-admin', array( '/two/' => 'administrator' ) );
	$add( 'two-editor', array( '/' => 'subscriber', '/two/' => 'editor' ) );
	$add( 'three-editor', array( '/three/' => 'editor' ) );
	$add( 'outsider', array() );
	$add( 'writer', array( '/' => 'author' ) ); // Wrote a page on site two, but has no role there.
	$w = get_user_by( 'login', 'writer' )->ID;
	update_user_meta( $w, 'test_secret', 'secret' );
	WP_Application_Passwords::create_new_application_password( $w, array( 'name' => 'app' ) );
	WP_Application_Passwords::create_new_application_password( get_user_by( 'login', 'two-admin' )->ID, array( 'name' => 'app' ) );
	$net = get_user_by( 'login', 'netadmin' )->ID;
	grant_super_admin( $add( 'other-net', array( '/two/' => 'editor' ) ) ); // Another network administrator, with a role on site two.
	foreach ( get_sites() as $s ) {
		if ( '/' !== $s->path ) {
			remove_user_from_blog( $net, $s->blog_id );
		}
	}
	t_ok( is_super_admin( $net ), 'network set up' );
}

if ( 'content' === $phase ) {
	$me  = $names[ get_blog_details()->path ];
	$who = array( 'main' => 'main-editor', 'two' => 'two-editor', 'three' => 'three-editor' );
	wp_set_current_user( get_user_by( 'login', $who[ $me ] )->ID );
	$img = t_image( "Image $me" );
	$url = t_url( $img );
	$id  = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => "Page $me", 'post_content' => '<p>Hello</p><img src="' . $url . '"> <a href="' . home_url( '/about/' ) . '">about</a>' ) );
	set_post_thumbnail( $id, $img );
	wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => "Written by writer $me", 'post_author' => get_user_by( 'login', 'writer' )->ID ) );
	update_user_option( get_current_user_id(), 'test_pref', "pref $me" );
	t_save( "ms-$me", array( 'sid' => t_sid( $id ), 'file' => get_post_meta( $img, '_wp_attached_file', true ) ) );
}

if ( 'refused' === $phase ) {
	// Even asked directly, live doesn't hand over the network's tables or another site's.
	$c = LivePull_Puller::client();
	$c->with_full_grant( getenv( 'LIVEPULL_TEST_GRANT' ) );
	$list = $c->get( 'db-tables' );
	$have = is_wp_error( $list ) ? array() : wp_list_pluck( $list['tables'], 'name' );
	t_ok( in_array( 'posts', $have, true ) && in_array( 'users', $have, true ) && in_array( 'usermeta', $have, true ), 'the copy includes its posts and people' );
	t_eq( array_values( array_intersect( $have, array( 'blogs', 'blogmeta', 'site', 'sitemeta', 'signups', 'registration_log', '2_posts', '3_posts', '2_options' ) ) ), array(), 'but none of the network\'s tables or other sites\' tables' );
	foreach ( array( 'sitemeta', 'signups', '3_posts' ) as $t ) {
		t_ok( is_wp_error( $c->get( 'db-rows', array( 'table' => $t, 'pk' => '', 'cursor' => '', 'limit' => 5 ) ) ), "asking for $t directly is refused" );
	}
	$got = $c->get( 'db-rows', array( 'table' => 'users', 'pk' => '', 'cursor' => '', 'limit' => 100 ) );
	t_ok( ! is_wp_error( $got ) && ! in_array( 'outsider', wp_list_pluck( $got['rows'], 'user_login' ), true ), 'asking for users directly doesn\'t give other people' );
	$seen = array();
	$cur  = '';
	for ( $i = 0; $i < 20; $i++ ) {
		$p    = $c->get( 'db-rows', array( 'table' => 'usermeta', 'pk' => 'umeta_id', 'cursor' => $cur, 'limit' => 1 ) );
		$seen = array_merge( $seen, wp_list_pluck( $p['rows'], 'umeta_id' ) );
		$cur  = $p['cursor'];
		if ( $p['done'] ) {
			break;
		}
	}
	$all = $c->get( 'db-rows', array( 'table' => 'usermeta', 'pk' => 'umeta_id', 'cursor' => '', 'limit' => 1000 ) );
	t_ok( $seen && wp_list_pluck( $all['rows'], 'umeta_id' ) === $seen && count( array_unique( $seen ) ) === count( $seen ), 'people\'s settings page correctly: nothing missed or sent twice' );
}

if ( 'verify' === $phase ) {
	$me     = $names[ $site ];
	$people = array(
		'main'  => array( 'main-editor' => 'editor', 'netadmin' => 'administrator', 'two-editor' => 'subscriber', 'writer' => 'author' ),
		'two'   => array( 'netadmin' => 'administrator', 'two-admin' => 'administrator', 'two-editor' => 'editor', 'other-net' => 'editor', 'writer' => '' ),
		'three' => array( 'netadmin' => 'administrator', 'three-editor' => 'editor', 'writer' => '' ),
	);
	$got = array();
	foreach ( get_users( array( 'blog_id' => 0 ) ) as $u ) {
		$got[ $u->user_login ] = implode( ',', $u->roles );
	}
	ksort( $got );
	ksort( $people[ $me ] );
	t_eq( $got, $people[ $me ], "$me: only this site's people came across, each with their role here" );
	t_ok( ! is_wp_error( wp_authenticate( 'netadmin', 'net' ) ), "$me: the network administrator can log in to the copy" );
	if ( 'main' !== $me ) {
		$w = get_user_by( 'login', 'writer' );
		t_eq( array( $w->user_email, get_user_meta( $w->ID, '_application_passwords', true ), get_user_meta( $w->ID, 'test_secret', true ) ), array( '', '', '' ), "$me: nor their email address, app passwords or other settings" );
		t_eq( get_user_by( 'login', 'writer' )->user_pass, '', "$me: someone who only wrote content there has no password here" );
		t_ok( is_wp_error( wp_authenticate( 'writer', 'pass-writer' ) ) && is_wp_error( wp_authenticate( 'writer', '' ) ), "$me: so can't log in" );
	}
	$ed = array( 'main' => 'main-editor', 'two' => 'two-editor', 'three' => 'three-editor' );
	$eu = get_user_by( 'login', $ed[ $me ] );
	t_ok( ! is_wp_error( wp_authenticate( $ed[ $me ], 'pass-' . $ed[ $me ] ) ), "$me: people with a role can log in" );
	t_eq( get_user_option( 'test_pref', $eu->ID ), "pref $me", "$me: their settings on this site came too" );
	$odd = $wpdb->get_col( "SELECT meta_key FROM {$wpdb->usermeta} WHERE meta_key REGEXP '^(wp|loc)_[0-9]+_' OR meta_key IN ('primary_blog','source_domain','session_tokens','_application_passwords')" );
	t_eq( $odd, array(), "$me: nothing about the network's other sites" );
	if ( 'two' === $me ) {
		$o = get_user_by( 'login', 'other-net' );
		t_eq( array( $o->user_pass, $o->user_email ), array( '', '' ), "$me: a network administrator who didn't make the grant code comes across by name only" );
	}
	$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->users}" );
	t_ok( ! in_array( 'spam', $cols, true ), "$me: the users table is a single site's" );
	$tables = $wpdb->get_col( 'SHOW TABLES' );
	t_eq( array_values( preg_grep( '/_(blogs|blogmeta|site|sitemeta|signups|registration_log|\d+_\w+)$/', $tables ) ), array(), "$me: no network tables here" );

	$s  = t_load( "ms-$me" );
	$id = t_local( $s['sid'] );
	$p  = get_post( $id );
	t_eq( $p ? $p->post_title : '', "Page $me", "$me: its content came across" );
	t_eq( $p ? get_the_author_meta( 'user_login', $p->post_author ) : '', $ed[ $me ], "$me: with its author" );
	$w = get_posts( array( 'post_type' => 'page', 'title' => "Written by writer $me" ) );
	t_eq( $w ? get_the_author_meta( 'display_name', $w[0]->post_author ) : '', 'Writer', "$me: authors with no role there keep their name on it" );
	$up = wp_get_upload_dir();
	t_ok( false === strpos( $up['basedir'], '/sites/' ) && file_exists( $up['basedir'] . '/' . $s['file'] ), "$me: its uploads are in the normal uploads folder" );
	t_ok( ! is_dir( $up['basedir'] . '/sites' ), "$me: other sites' uploads didn't come across" );
	t_ok( false !== strpos( $p->post_content, $up['baseurl'] . '/' . $s['file'] ), "$me: images in the content point there" );
	t_ok( false === strpos( $p->post_content, 'localhost:8103' ), "$me: no live addresses left in it" );
	t_eq( t_fetch( get_the_post_thumbnail_url( $id, 'full' ) )['code'], 200, "$me: the featured image loads" );
	t_eq( t_fetch( get_permalink( $id ) )['code'], 200, "$me: the page loads" );
	t_ok( t_plugin_active( 'livepull/livepull.php' ), "$me: LivePull is still on" );
}

if ( 'edit' === $phase ) {
	wp_set_current_user( get_user_by( 'login', 'two-editor' )->ID );
	$map = LivePull_Ids::map( 'post' );
	wp_update_post( array( 'ID' => $map[ t_load( 'ms-two' )['sid'] ], 'post_content' => 'edited on site two' ) );
}

if ( 'edit_here' === $phase ) {
	wp_update_post( array( 'ID' => t_local( t_load( 'ms-two' )['sid'] ), 'post_content' => 'edited here' ) );
}

if ( 'verify_pull' === $phase ) {
	$key = 'post:' . t_load( 'ms-two' )['sid'];
	$c   = LivePull_Puller::conflicts();
	t_ok( isset( $c[ $key ] ) && 0 === strpos( LivePull_Puller::who_when( $c[ $key ] ), 'Last changed on live by Two-editor on ' ), 'pulling from a site on a network works, and its conflicts say who' );
	$r = LivePull_Puller::take( $key );
	t_eq( is_wp_error( $r ) ? $r->get_error_message() : get_post_field( 'post_content', t_local( t_load( 'ms-two' )['sid'] ) ), 'edited on site two', 'and "Use live version" works' );
}

/** What LivePull keeps for the current site. */
$left = function () use ( $wpdb ) {
	return array(
		'settings' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%livepull\_%'" ),
		'ids'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_livepull_id'" ),
		'log'      => count( $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}livepull\_log'" ) ),
		'jobs'     => (int) (bool) wp_next_scheduled( 'livepull_daily' ),
		'folder'   => count( glob( wp_get_upload_dir()['basedir'] . '/livepull-*', GLOB_ONLYDIR ) ),
	);
};

if ( 'before_uninstall' === $phase ) {
	LivePull_Config::work_dir( 'lists' );
	t_eq( count( array_filter( $left() ) ), 5, get_blog_details()->path . ': has LivePull data before deleting' );
}

if ( 'verify_uninstall' === $phase ) {
	t_eq( array_filter( $left() ), array(), get_blog_details()->path . ': deleting LivePull removed all of it' );
	t_ok( (bool) get_posts( array( 'post_type' => 'page', 'title' => 'Page ' . $names[ get_blog_details()->path ] ) ), get_blog_details()->path . ': and left the content' );
}
