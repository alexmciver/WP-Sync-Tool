<?php
// A menu rebuilt on live without it being recorded, leftover links here, and links to live
// written with and without www, http or https.
require getenv( 'LIVEPULL_TEST_LIB' );
$phase = isset( $args[0] ) ? $args[0] : '';

function mr_link( $menu, $title, $url, $parent = 0 ) {
	return wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => 'custom', 'menu-item-url' => $url, 'menu-item-title' => $title, 'menu-item-parent-id' => $parent, 'menu-item-status' => 'publish' ) );
}

function mr_page( $menu, $page, $title = '' ) {
	return wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => 'post_type', 'menu-item-object' => 'page', 'menu-item-object-id' => $page, 'menu-item-title' => $title, 'menu-item-status' => 'publish' ) );
}

function mr_titles( $menu ) {
	return wp_list_pluck( (array) wp_get_nav_menu_items( $menu ), 'title' );
}

if ( 'create' === $phase ) {
	$menu = wp_create_nav_menu( 'Rebuilt menu' );
	$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Rebuilt about' ) );
	$host = preg_replace( '#^https?://#', '', home_url() );
	mr_page( $menu, $page );
	mr_link( $menu, 'With www', 'https://www.' . $host . '/a/' );
	mr_link( $menu, 'No scheme', '//' . $host . '/b/' );
	mr_link( $menu, 'Relative', '/c/' );
	mr_link( $menu, 'Elsewhere', 'https://www.' . $host . '.example.com/d/' );
	t_save( 'menus-rebuilt', array( 'menu' => t_sid( $menu, 'term' ), 'page' => t_sid( $page ) ) );
}

if ( 'verify' === $phase ) {
	$s    = t_load( 'menus-rebuilt' );
	$urls = array();
	foreach ( (array) wp_get_nav_menu_items( t_local( $s['menu'], 'term' ) ) as $i ) {
		$urls[ $i->title ] = $i->url;
	}
	t_eq( count( $urls ), 5, 'every link pulled once' );
	t_eq( $urls['With www'], home_url( '/a/' ), 'a www link to live uses the local address' );
	t_eq( $urls['No scheme'], preg_replace( '#^https?:#', '', home_url( '/b/' ) ), 'a link with no http or https uses the local address' );
	t_eq( $urls['Relative'], '/c/', 'a relative link is left as it is' );
	t_eq( $urls['Elsewhere'], 'https://www.' . T_LIVE . '.example.com/d/', 'another site\'s address is left as it is' );
}

if ( 'local_change' === $phase ) {
	$s    = t_load( 'menus-rebuilt' );
	$menu = t_local( $s['menu'], 'term' );
	// Already here when the copy was made, so not recorded as local changes.
	LivePull_Logger::suspend();
	$twin = mr_link( $menu, 'Shop', home_url( '/shop/' ) );
	mr_link( $menu, 'Old link', home_url( '/old/' ) );
	LivePull_Logger::resume();
	t_save( 'menus-rebuilt', $s + array( 'twin' => $twin ) );
	mr_link( $menu, 'Added here', home_url( '/mine/' ) );
}

if ( 'change' === $phase ) {
	$s    = t_load( 'menus-rebuilt' );
	$menu = t_local( $s['menu'], 'term' );
	LivePull_Logger::suspend();
	foreach ( wp_get_nav_menu_items( $menu ) as $i ) {
		wp_delete_post( $i->ID, true );
	}
	mr_page( $menu, t_local( $s['page'] ), 'About us' );
	$shop = mr_link( $menu, 'Shop', home_url( '/shop/' ) );
	mr_link( $menu, 'Hats', home_url( '/shop/hats/' ), $shop );
	LivePull_Logger::resume();
	wp_update_nav_menu_object( $menu, array( 'menu-name' => 'Rebuilt menu', 'description' => 'v2' ) );
}

if ( 'verify_change' === $phase ) {
	$s     = t_load( 'menus-rebuilt' );
	$menu  = t_local( $s['menu'], 'term' );
	$items = array_column( (array) wp_get_nav_menu_items( $menu ), null, 'title' );
	$names = mr_titles( $menu );
	sort( $names );
	t_eq( $names, array( 'About us', 'Added here', 'Hats', 'Shop' ), 'the menu matches live, plus the link added here' );
	t_eq( (int) $items['About us']->object_id, t_local( $s['page'] ), 'the page link opens the local page' );
	t_eq( (int) $items['Shop']->ID, (int) $s['twin'], 'a link that was already here is reused, not doubled' );
	t_eq( (int) $items['Hats']->menu_item_parent, (int) $items['Shop']->ID, 'the submenu link sits under its parent' );

	// A held-back link: the rest of the menu is left alone.
	LivePull_Logger::suspend();
	mr_link( $menu, 'Older still', home_url( '/older/' ) );
	LivePull_Logger::resume();
	$hats = 'post:' . LivePull_Ids::for_post( $items['Hats']->ID );
	update_option( LivePull_Puller::HELD, array( $hats => array( 'label' => 'Hats', 'group' => '', 'time' => time() ) ), false );
	LivePull_Puller::take_many( array( 'term:' . $s['menu'] ) );
	t_ok( in_array( 'Older still', mr_titles( $menu ), true ), 'nothing is removed while one of live\'s links is held back' );
	delete_option( LivePull_Puller::HELD );
	LivePull_Puller::take_many( array( 'term:' . $s['menu'] ) );
	t_ok( ! in_array( 'Older still', mr_titles( $menu ), true ) && in_array( 'Added here', mr_titles( $menu ), true ), 'once it isn\'t, the leftover goes and the link added here stays' );
}

if ( 'verify_full' === $phase ) {
	$s = t_load( 'menus-rebuilt' );
	$n = mr_titles( t_local( $s['menu'], 'term' ) );
	sort( $n );
	t_eq( $n, array( 'About us', 'Added here', 'Hats', 'Shop' ), 'after a full copy the menu matches live, and the local link is kept' );
}
