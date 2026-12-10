<?php
/**
 * Put back: undo a deletion from the change log.
 *
 * When a page, post, product, category, tag, menu link or whole menu is deleted, LivePull keeps
 * a copy of it as it was (the same description of an item that pulls use) for 30 days. The change
 * log row then has a "Put back" button, which brings it back exactly as it was: same address,
 * content, custom fields, categories, featured image, and for a menu, every link in its place.
 * A menu location changed to show a different menu (or none) can be put back the same way.
 *
 * Media files themselves aren't kept (WordPress deletes them from the disk), so media isn't
 * offered; a post put back still points at any image that's still in the library.
 *
 * @package LivePull
 */

defined( 'ABSPATH' ) || exit;

final class LivePull_Undo {

	/** Days a deleted item can be put back. */
	const DAYS = 30;

	/** Menu links deleted in this request, by menu: a deleted menu is put back with all of them. */
	private static $menu_items = array();

	/** Where kept copies live (inside LivePull's protected folder in uploads). */
	private static function dir() {
		return LivePull_Config::work_dir( 'undo' );
	}

	private static function file( $row_id ) {
		return self::dir() . '/' . (int) $row_id . '.json';
	}

	/* -------------------------------------------------------------- Keeping */

	/**
	 * The item's description, taken just before it's deleted (or null if it can't be described).
	 *
	 * @param string $type 'post' or 'term'.
	 * @param int    $id   Its ID.
	 * @return array|null
	 */
	public static function snapshot( $type, $id ) {
		$was                          = LivePull_Exporter::$read_only;
		LivePull_Exporter::$read_only = true; // Never give anything a new ID mid-deletion.
		try {
			$item = 'post' === $type ? LivePull_Exporter::post( (int) $id ) : LivePull_Exporter::term( (int) $id );
		} finally {
			LivePull_Exporter::$read_only = $was;
		}
		if ( ! is_array( $item ) || ! empty( $item['deleted'] ) ) {
			return null;
		}
		if ( 'term' === $type ) {
			// The posts in it (WordPress takes them out when it's deleted), to put back in it.
			$t = get_term( (int) $id );
			if ( $t && ! is_wp_error( $t ) && 'nav_menu' !== $t->taxonomy ) {
				$item['_members'] = array();
				foreach ( array_slice( (array) get_objects_in_term( (int) $id, $t->taxonomy ), 0, 2000 ) as $pid ) {
					$psid = LivePull_Ids::for_post( (int) $pid, false ) ?: LivePull_Logger::deleted_sid( 'post', (int) $pid );
					if ( $psid ) {
						$item['_members'][] = $psid;
					}
				}
			}
		}
		if ( 'post' === $type && isset( $item['post']['post_status'] ) && 'trash' === $item['post']['post_status'] ) {
			// Deleted from the Bin: put back as it was before it went in the Bin.
			$was = isset( $item['meta']['_wp_trash_meta_status'] ) ? (array) $item['meta']['_wp_trash_meta_status'] : array();
			$item['post']['post_status'] = $was ? (string) reset( $was ) : 'draft';
			$item['post']['post_name']   = preg_replace( '/__trashed(-\d+)?$/', '', (string) $item['post']['post_name'] );
			unset( $item['meta']['_wp_trash_meta_status'], $item['meta']['_wp_trash_meta_time'], $item['meta']['_wp_desired_post_slug'] );
		}
		return $item;
	}

	/** Children deleted with their parent in this request (WooCommerce variations), by parent ID. */
	private static $children = array();

	/** Rows kept in this request, by post ID (so children deleted after their parent join it). */
	private static $rows = array();

	/**
	 * A product variation about to be deleted: kept with its product. WooCommerce deletes the
	 * product first, so a variation joins the product's kept copy if it's already there.
	 */
	public static function note_child( $parent_id, array $item ) {
		$row = isset( self::$rows[ (int) $parent_id ] ) ? self::$rows[ (int) $parent_id ] : 0;
		if ( $row && file_exists( self::file( $row ) ) ) {
			$d = json_decode( (string) file_get_contents( self::file( $row ) ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- LivePull's own protected folder.
			if ( is_array( $d ) && isset( $d['items'] ) ) {
				$d['items'][] = $item;
				$json         = wp_json_encode( $d );
				if ( false !== $json ) {
					file_put_contents( self::file( $row ), $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- LivePull's own protected folder.
				}
				return;
			}
		}
		self::$children[ (int) $parent_id ][] = $item;
	}

	/** The children noted for a parent that's being deleted. */
	public static function children( $parent_id ) {
		return isset( self::$children[ (int) $parent_id ] ) ? self::$children[ (int) $parent_id ] : array();
	}

	/** A menu link about to be deleted: noted with its menu, in case the whole menu goes. */
	public static function note_menu_item( $post_id, array $item ) {
		foreach ( (array) wp_get_object_terms( (int) $post_id, 'nav_menu', array( 'fields' => 'ids' ) ) as $menu_id ) {
			if ( is_numeric( $menu_id ) ) {
				self::$menu_items[ (int) $menu_id ][] = $item;
			}
		}
	}

	/** The menu links noted for a menu that's being deleted. */
	public static function menu_items( $menu_id ) {
		return isset( self::$menu_items[ (int) $menu_id ] ) ? self::$menu_items[ (int) $menu_id ] : array();
	}

	/**
	 * Keep copies for a change log row, so it can be put back.
	 *
	 * @param int   $row_id Change log row.
	 * @param array $items  Item descriptions (the item itself first; a menu's links after it).
	 */
	public static function keep( $row_id, array $items, $type = '', $sid = '' ) {
		if ( ! $row_id ) {
			return;
		}
		wp_delete_file( self::file( $row_id ) ); // Never leave an older copy under this row's number.
		$items = array_values( array_filter( $items ) );
		if ( ! $items ) {
			return;
		}
		// Which row it belongs to, checked before putting back: row numbers can be reused (a
		// Copy everything brings live's change log, with its own numbers).
		$json = wp_json_encode( array( 'row' => (int) $row_id, 'type' => (string) $type, 'sync_id' => (string) $sid, 'items' => $items ) );
		if ( false !== $json ) {
			file_put_contents( self::file( $row_id ), $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- LivePull's own protected folder.
			if ( 'post' === $type && ! empty( $items[0]['remote_id'] ) ) {
				self::$rows[ (int) $items[0]['remote_id'] ] = (int) $row_id;
			}
		}
		self::tidy();
	}

	/** Forget every kept copy (after Copy everything replaces the change log they belong to). */
	public static function forget_all() {
		foreach ( (array) glob( self::dir() . '/*.json' ) as $f ) {
			if ( is_string( $f ) ) {
				wp_delete_file( $f );
			}
		}
	}

	/** Remove copies older than DAYS (at most once a day). */
	public static function tidy( $now = false ) {
		if ( ! $now && get_transient( 'livepull_undo_tidied' ) ) {
			return;
		}
		set_transient( 'livepull_undo_tidied', 1, DAY_IN_SECONDS );
		foreach ( (array) glob( self::dir() . '/*.json' ) as $f ) {
			if ( is_string( $f ) && filemtime( $f ) < time() - self::DAYS * DAY_IN_SECONDS ) {
				wp_delete_file( $f );
			}
		}
	}

	/* ------------------------------------------------------------ Putting back */

	/**
	 * Whether this change log row can be put back now: a kept copy exists, it's recent enough,
	 * and the item isn't already here again.
	 *
	 * @param object $r Log row.
	 * @return bool
	 */
	public static function can( $r ) {
		if ( 'event' === $r->source ) {
			return 'menu_loc' === $r->action && null !== self::menu_location( $r );
		}
		if ( 'delete' !== $r->action || ! in_array( $r->object_type, array( 'post', 'term' ), true ) ) {
			return false;
		}
		if ( strtotime( $r->created_at . ' UTC' ) < time() - self::DAYS * DAY_IN_SECONDS ) {
			return false;
		}
		$kept = self::read( $r );
		if ( ! $kept ) {
			return false;
		}
		$first = $kept[0];
		if ( '' !== LivePull_Importer::refused( $first ) ) {
			return false; // A kind of content this site doesn't take.
		}
		return ! self::here( $r->object_type, $r->sync_id ); // Already back (or never really gone).
	}

	/** Is this item on the site now? (IDs looked up once per request.) */
	private static function here( $type, $sid, $fresh = false ) {
		static $maps = array();
		if ( $fresh || ! isset( $maps[ $type ] ) ) {
			$maps[ $type ] = LivePull_Ids::map( $type );
		}
		return isset( $maps[ $type ][ $sid ] ) ? (int) $maps[ $type ][ $sid ] : 0;
	}

	/**
	 * The kept copies for a row, if the file belongs to it (same row, item and kind).
	 *
	 * @return array[]|null
	 */
	private static function read( $r ) {
		$f = self::file( (int) $r->id );
		if ( ! file_exists( $f ) ) {
			return null;
		}
		$d = json_decode( (string) file_get_contents( $f ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- LivePull's own protected folder.
		if ( ! is_array( $d ) || empty( $d['items'] ) || (int) $d['row'] !== (int) $r->id || (string) $d['sync_id'] !== (string) $r->sync_id || (string) $d['type'] !== (string) $r->object_type ) {
			return null; // Not this row's copy.
		}
		return array_values( array_filter( (array) $d['items'], 'is_array' ) );
	}

	/**
	 * Put back what a change log row removed.
	 *
	 * @param int $row_id Change log row.
	 * @return true|WP_Error
	 */
	public static function put_back( $row_id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', LivePull_Config::table(), (int) $row_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- LivePull's own log table.
		if ( ! $r || ! self::can( $r ) ) {
			return new WP_Error( 'livepull_undo_gone', __( 'That can\'t be put back any more (it\'s already back, or the copy is over 30 days old).', 'livepull' ) );
		}
		if ( 'event' === $r->source ) {
			return self::put_back_location( $r );
		}
		$items = self::read( $r );
		if ( ! $items ) {
			return new WP_Error( 'livepull_undo_read', __( 'The kept copy couldn\'t be read, so nothing was changed.', 'livepull' ) );
		}
		// Only what isn't here now (a menu link someone already added back stays as it is).
		$items = array_values( array_filter( $items, function ( $i ) {
			return ! empty( $i['sync_id'] ) && ! empty( $i['type'] ) && ! self::here( $i['type'], $i['sync_id'] );
		} ) );
		foreach ( $items as $k => $i ) {
			// A category or menu someone has made since with the same name keeps its own: this one
			// comes back alongside it with its own address, never taking it over.
			if ( 'term' === $i['type'] && ! empty( $i['term']['slug'] ) && ! empty( $i['term']['taxonomy'] ) && term_exists( $i['term']['slug'], $i['term']['taxonomy'] ) ) {
				$items[ $k ]['term']['slug'] = wp_unique_term_slug( $i['term']['slug'], (object) array( 'taxonomy' => $i['term']['taxonomy'], 'parent' => 0 ) );
			}
		}
		LivePull_Importer::reset_cache();
		$here = array(
			'home'           => home_url(),
			'siteurl'        => site_url(),
			'upload_baseurl' => wp_get_upload_dir()['baseurl'],
		);
		// Offline: only what was kept, never anything fetched from live.
		$imp = new LivePull_Importer( LivePull_Puller::client(), $here, array( 'theirs' => true, 'url_replace' => false, 'match' => false, 'offline' => true ) );
		$rep = $imp->run( $items );
		LivePull_Importer::reset_cache();
		$maps = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		self::here( 'post', '', true );
		self::here( 'term', '', true );
		self::record( $items, $maps ); // Whatever came back, even if the main item didn't.
		if ( ! isset( $maps[ $r->object_type ][ $r->sync_id ] ) ) {
			$why = ! empty( $rep['errors'] ) ? implode( '; ', (array) $rep['errors'] ) : ( ! empty( $rep['skipped'] ) ? implode( '; ', (array) $rep['skipped'] ) : '' );
			/* translators: %s: the reason */
			return new WP_Error( 'livepull_undo_failed', '' !== $why ? sprintf( __( 'It couldn\'t be put back: %s', 'livepull' ), $why ) : __( 'It couldn\'t be put back.', 'livepull' ) );
		}
		// A category or tag gets back the posts that were in it (those still here).
		foreach ( $items as $i ) {
			if ( 'term' === $i['type'] && ! empty( $i['_members'] ) && isset( $maps['term'][ $i['sync_id'] ] ) && ! empty( $i['term']['taxonomy'] ) ) {
				foreach ( (array) $i['_members'] as $psid ) {
					if ( isset( $maps['post'][ $psid ] ) ) {
						wp_set_object_terms( (int) $maps['post'][ $psid ], array( (int) $maps['term'][ $i['sync_id'] ] ), $i['term']['taxonomy'], true );
					}
				}
			}
		}
		wp_delete_file( self::file( $r->id ) );
		return true;
	}

	/** Note what came back as this person's change (so it's protected from pulls and can be pushed). */
	private static function record( array $items, array $maps ) {
		foreach ( $items as $i ) {
			$type = isset( $i['type'] ) ? $i['type'] : '';
			if ( isset( $maps[ $type ][ $i['sync_id'] ] ) ) {
				$id   = $maps[ $type ][ $i['sync_id'] ];
				$name = 'post' === $type ? LivePull_Logger::post_name( get_post( $id ) ) : ( get_term( $id ) && ! is_wp_error( get_term( $id ) ) ? get_term( $id )->name : '' );
				$kind = 'post' === $type ? get_post_type( $id ) : ( get_term( $id ) && ! is_wp_error( get_term( $id ) ) ? get_term( $id )->taxonomy : '' );
				LivePull_Logger::insert( $type, $i['sync_id'], $id, 'upsert', 'local', array( 'restored', 'was:' . $kind . ':' . $name ) );
			}
		}
	}

	/** A menu location row: [ location, menu ID it showed before ] if that menu still exists. */
	private static function menu_location( $r ) {
		$p = explode( '|', (string) $r->detail, 2 );
		$v = isset( $p[1] ) ? explode( "\x1f", $p[1] ) : array();
		if ( count( $v ) < 4 || '' === $v[2] ) {
			return null;
		}
		$old = (int) $v[3];
		if ( $old && ( ! get_term( $old, 'nav_menu' ) || is_wp_error( get_term( $old, 'nav_menu' ) ) ) ) {
			// Deleted and put back since: it has a new ID, found by LivePull's own ID for it.
			$map = LivePull_Ids::map( 'term' );
			$old = isset( $v[4] ) && '' !== $v[4] && isset( $map[ $v[4] ] ) ? (int) $map[ $v[4] ] : 0;
			if ( ! $old ) {
				return null; // That menu is gone (put the menu back first).
			}
		}
		$now = get_nav_menu_locations();
		if ( ( isset( $now[ $v[2] ] ) ? (int) $now[ $v[2] ] : 0 ) === $old ) {
			return null; // Already showing it.
		}
		return array( $v[2], $old );
	}

	private static function put_back_location( $r ) {
		$loc = self::menu_location( $r );
		if ( ! $loc ) {
			return new WP_Error( 'livepull_undo_gone', __( 'That menu location is already as it was, or its menu is gone (put the menu back first).', 'livepull' ) );
		}
		$all            = (array) get_theme_mod( 'nav_menu_locations' );
		$all[ $loc[0] ] = $loc[1];
		set_theme_mod( 'nav_menu_locations', $all );
		return true;
	}
}
