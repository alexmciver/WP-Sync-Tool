<?php
// Conflicts: edited on both sides → left alone and reported; resolving with live's version works.
require getenv( 'LIVEPULL_TEST_LIB' );
$phase = isset( $args[0] ) ? $args[0] : '';

if ( 'create' === $phase ) {
	$p = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Conflict page', 'post_content' => 'original' ) );
	$q = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Local-only edit page', 'post_content' => 'original' ) );
	t_save( 'conflict', array( 'p' => t_sid( $p ), 'q' => t_sid( $q ) ) );
}

if ( 'local_change' === $phase ) {
	// Made separately on both sites (as if staging was copied before LivePull was installed):
	// a page with the same slug, and an image with the same file.
	LivePull_Logger::suspend(); // Already there before LivePull was watching: not a local edit.
	wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Already here page', 'post_name' => 'already-here-page', 'post_content' => 'made on both' ) );
	wp_insert_post( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'already-here', 'post_mime_type' => 'image/jpeg', 'meta_input' => array( '_wp_attached_file' => '2020/01/already-here.jpg' ) ) );
	LivePull_Logger::resume();
	$s = t_load( 'conflict' );
	wp_update_post( array( 'ID' => t_local( $s['p'] ), 'post_content' => 'edited locally' ) );
	wp_update_post( array( 'ID' => t_local( $s['q'] ), 'post_content' => 'edited locally only' ) );
}

if ( 'change' === $phase ) {
	wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Already here page', 'post_name' => 'already-here-page', 'post_content' => 'made on both' ) );
	wp_insert_post( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'already-here', 'post_mime_type' => 'image/jpeg', 'meta_input' => array( '_wp_attached_file' => '2020/01/already-here.jpg' ) ) );
	$s = t_load( 'conflict' );
	wp_update_post( array( 'ID' => t_local( $s['p'] ), 'post_content' => 'edited on live' ) );
}

if ( 'verify_preview' === $phase ) {
	// Check for changes: items already here are listed as "already here", not as new.
	$state = LivePull_Puller::start( array( 'dry_run' => true ) );
	do {
		$state = LivePull_Puller::step( $state, 5 );
	} while ( ! is_wp_error( $state ) && ! $state['done'] );
	$by_label = array();
	foreach ( is_wp_error( $state ) ? array() : $state['preview'] as $p ) {
		$by_label[ $p['label'] ] = $p['action'];
	}
	$page = array_values( array_filter( array_keys( $by_label ), function ( $l ) { return false !== strpos( $l, 'Already here page' ); } ) );
	$img  = array_values( array_filter( array_keys( $by_label ), function ( $l ) { return false !== strpos( $l, 'already-here' ) && false === strpos( $l, 'page' ); } ) );
	t_eq( $page ? $by_label[ $page[0] ] : 'missing', 'match', 'a page already on this site is listed as "already here", not new' );
	t_eq( $img ? $by_label[ $img[0] ] : 'missing', 'match', 'an image already on this site is listed as "already here", not new' );
}

if ( 'verify_change' === $phase ) {
	$pages = get_posts( array( 'post_type' => 'page', 'name' => 'already-here-page', 'post_status' => 'any', 'numberposts' => -1 ) );
	t_eq( count( $pages ), 1, 'pulling it links the two: no duplicate page' );
	$imgs = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => '_wp_attached_file', 'meta_value' => '2020/01/already-here.jpg' ) );
	t_eq( count( $imgs ), 1, 'no duplicate image either' );

	$s = t_load( 'conflict' );
	$p = t_local( $s['p'] );
	t_eq( get_post_field( 'post_content', $p ), 'edited locally', 'edited on both sides: local version kept' );
	t_ok( isset( LivePull_Puller::conflicts()[ 'post:' . $s['p'] ] ), 'reported as a conflict' );
	t_eq( get_post_field( 'post_content', t_local( $s['q'] ) ), 'edited locally only', 'local-only edit untouched' );
	$r = LivePull_Puller::take( 'post:' . $s['p'] );
	t_ok( ! is_wp_error( $r ), 'resolving with live\'s version succeeds' );
	t_eq( get_post_field( 'post_content', $p ), 'edited on live', 'live version applied' );
	t_ok( ! isset( LivePull_Puller::conflicts()[ 'post:' . $s['p'] ] ), 'conflict cleared' );
}

if ( 'before_copy' === $phase ) {
	// Live edits the page that was only edited locally: Copy everything must keep the local
	// version and list it as a conflict.
	$s = t_load( 'conflict' );
	wp_update_post( array( 'ID' => t_local( $s['q'] ), 'post_content' => 'edited on live before the copy' ) );
}

if ( 'verify_full' === $phase ) {
	// Copy everything keeps local edits since the last pull: the conflicting page keeps your
	// version and stays a conflict; the local-only edit stays; drafts made only here survive.
	$s = t_load( 'conflict' );
	t_eq( get_post_field( 'post_content', t_local( $s['q'] ) ), 'edited locally only', 'Copy everything keeps a local edit' );
	$locals = get_posts( array( 'post_type' => 'post', 'post_status' => 'draft', 'numberposts' => -1, 'title' => 'Local only 1' ) );
	t_eq( count( $locals ), 1, 'Copy everything keeps posts that only exist here' );
	t_ok( isset( LivePull_Importer::locally_changed()[ 'post:' . $s['q'] ] ), 'kept edits still count as local changes, so later pulls protect them' );
	t_ok( isset( LivePull_Puller::conflicts()[ 'post:' . $s['q'] ] ), 'an item live also changed is listed as a conflict' );
	$r = LivePull_Puller::take( 'post:' . $s['q'] );
	t_ok( ! is_wp_error( $r ) && 'edited on live before the copy' === get_post_field( 'post_content', t_local( $s['q'] ) ), 'and "Use live version" still works on it' );
}

