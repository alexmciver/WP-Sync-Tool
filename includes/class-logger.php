<?php
defined( 'ABSPATH' ) || exit;

// LivePull's job is moving content between databases, so it reads and writes tables directly
// (always through $wpdb with prepared values). Results are never cached on purpose: each read
// must see the database as it is right now.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Records every content change to the livepull_log table.
 *
 * On live, the log is the list of things to pull. On local, it records what the
 * developer has changed, so the importer can spot conflicts instead of overwriting.
 *
 * Rows only say "this object changed"; the importer always fetches the object's
 * current state, so we don't need to log every individual field change.
 */
final class LivePull_Logger {

	private static $suspended = 0;
	private static $seen      = array(); // Rows written this request: key => user => [ row ID, notes ].
	private static $deleting  = array(); // Objects being deleted: their meta clean-up isn't an "edit".
	private static $fields    = array(); // Post ID => notes on what an update changed (from post_updated).
	private static $menu_gone = array(); // Menu ID => links removed from it in this request.
	private static $gone_terms = array(); // Term ID => its LivePull ID, for terms deleted in this request.

	private static $gone_posts = array(); // Post ID => its LivePull ID, for posts being deleted in this request.

	/** The LivePull ID of a term deleted earlier in this request (its meta is gone by then), or ''. */
	public static function deleted_term_sid( $term_id ) {
		return isset( self::$gone_terms[ (int) $term_id ] ) ? (string) self::$gone_terms[ (int) $term_id ] : '';
	}

	/** The LivePull ID of a post or term being deleted in this request, or ''. */
	public static function deleted_sid( $type, $id ) {
		$list = 'post' === $type ? self::$gone_posts : self::$gone_terms;
		return isset( $list[ (int) $id ] ) ? (string) $list[ (int) $id ] : '';
	}

	/** Longest note kept with a change (what changed); longer lists end in "…". */
	const DETAIL_MAX = 250;

	public static function init() {
		// Make sure pre-existing content is stamped from its ORIGINAL data before an edit changes it.
		add_action( 'pre_post_update', array( __CLASS__, 'stamp_post' ), 1 );
		add_action( 'edit_terms', array( __CLASS__, 'stamp_term' ), 1 );

		add_action( 'post_updated', array( __CLASS__, 'post_fields_changed' ), 999, 3 );
		add_action( 'save_post', array( __CLASS__, 'saved_post' ), 999, 3 );
		add_action( 'add_attachment', array( __CLASS__, 'added_post' ), 999 );
		add_action( 'attachment_updated', array( __CLASS__, 'attachment_fields_changed' ), 999, 3 );
		add_action( 'edit_attachment', array( __CLASS__, 'saved_post' ), 999 );
		add_action( 'set_object_terms', array( __CLASS__, 'post_terms_changed' ), 999, 6 );
		add_action( 'before_delete_post', array( __CLASS__, 'delete_post' ), 1 );
		// Media is deleted through wp_delete_attachment(), which never fires before_delete_post.
		add_action( 'delete_attachment', array( __CLASS__, 'delete_post' ), 1 );
		// Restored from the Bin: it's this site's again, so a later deletion is a real change.
		add_action( 'untrashed_post', array( __CLASS__, 'untrashed_post' ), 1 );
		// Brought out of the Bin any other way (e.g. a later pull publishing it again): same.
		add_action( 'transition_post_status', array( __CLASS__, 'left_bin' ), 1, 3 );

		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'post_meta_changed' ), 999, 3 );
		}

		add_action( 'created_term', array( __CLASS__, 'touch_term' ), 999 );
		add_action( 'edited_term', array( __CLASS__, 'touch_term' ), 999 );
		add_action( 'pre_delete_term', array( __CLASS__, 'delete_term' ), 1 );
		foreach ( array( 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'term_meta_changed' ), 999, 3 );
		}

		// Pulled settings (site title, homepage, menu locations…).
		// Comments and reviews (pulled only by sites that switch them on).
		add_action( 'wp_insert_comment', array( __CLASS__, 'comment_saved' ), 999, 1 );
		add_action( 'edit_comment', array( __CLASS__, 'comment_saved' ), 999, 1 );
		add_action( 'wp_set_comment_status', array( __CLASS__, 'comment_saved' ), 999, 1 );
		add_action( 'delete_comment', array( __CLASS__, 'comment_deleted' ), 1, 1 );
		add_action( 'added_option', array( __CLASS__, 'option_added' ), 999, 2 );
		add_action( 'updated_option', array( __CLASS__, 'option_updated' ), 999, 3 );
		add_action( 'deleted_option', array( __CLASS__, 'option_deleted' ), 999 );

		// Duplicate Post / similar plugins copy all meta, including our ID. Give copies their own.
		add_action( 'added_post_meta', array( __CLASS__, 'dedupe_post_id' ), 1, 4 );
		add_filter( 'duplicate_post_excludelist_filter', array( __CLASS__, 'duplicate_post_exclude' ) );
	}

	public static function suspend() {
		self::$suspended++;
	}

	public static function resume() {
		self::$suspended = max( 0, self::$suspended - 1 );
	}

	public static function is_suspended() {
		return self::$suspended > 0;
	}

	/* ---------------------------------------------------------------- Posts */

	public static function stamp_post( $post_id ) {
		if ( ! self::$suspended ) {
			LivePull_Ids::for_post( $post_id );
		}
	}

	private static function post_loggable( $post ) {
		return $post
			&& 'auto-draft' !== $post->post_status
			&& LivePull_Config::recordable_post_type( $post->post_type );
	}

	/**
	 * Which of a post's own fields an update changed (title, content…), noted for the change log.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $after   After the update.
	 * @param WP_Post $before  Before it.
	 */
	public static function post_fields_changed( $post_id, $after, $before ) {
		if ( self::$suspended || ! $after instanceof WP_Post || ! $before instanceof WP_Post ) {
			return;
		}
		$map   = array( 'post_title' => 'title', 'post_content' => 'content', 'post_excerpt' => 'excerpt', 'post_name' => 'slug', 'post_date' => 'date', 'post_parent' => 'parent', 'menu_order' => 'order', 'post_author' => 'author', 'post_password' => 'password', 'comment_status' => 'comments' );
		$notes = array();
		foreach ( $map as $field => $note ) {
			if ( (string) $after->$field !== (string) $before->$field ) {
				$notes[] = $note;
			}
		}
		if ( 'auto-draft' === $before->post_status ) {
			$notes = array( 'added' ); // The editor's first real save of a new post.
		} elseif ( 'trash' === $before->post_status && 'trash' !== $after->post_status ) {
			$notes = array( 'status:restored' ); // Out of the Bin (its old address comes back too).
		} elseif ( $after->post_status !== $before->post_status ) {
			$notes[] = 'status:' . $after->post_status;
		}
		self::$fields[ (int) $post_id ] = isset( self::$fields[ (int) $post_id ] ) ? array_merge( self::$fields[ (int) $post_id ], $notes ) : $notes;
	}

	/** Media: WordPress says it was saved before saying what changed, so record it here. */
	public static function attachment_fields_changed( $post_id, $after, $before ) {
		self::post_fields_changed( $post_id, $after, $before );
		$notes = isset( self::$fields[ (int) $post_id ] ) ? self::$fields[ (int) $post_id ] : array();
		unset( self::$fields[ (int) $post_id ] );
		if ( $notes ) {
			self::touch_post( $post_id, $notes );
		}
	}

	/** save_post: a new post is "added"; an update notes the fields post_updated saw change. */
	public static function saved_post( $post_id, $post = null, $update = true ) {
		$notes = $update ? ( isset( self::$fields[ (int) $post_id ] ) ? self::$fields[ (int) $post_id ] : array() ) : array( 'added' );
		unset( self::$fields[ (int) $post_id ] );
		self::touch_post( $post_id, $notes );
	}

	public static function added_post( $post_id ) {
		self::touch_post( $post_id, array( 'added' ) );
	}

	/** Categories, tags or other terms set on a post: noted by taxonomy, only when they really changed. */
	public static function post_terms_changed( $object_id, $terms = array(), $tt_ids = array(), $taxonomy = '', $append = false, $old_tt_ids = array() ) {
		$a = array_map( 'intval', (array) $tt_ids );
		$b = array_map( 'intval', (array) $old_tt_ids );
		sort( $a );
		sort( $b );
		// Always recorded, even when the terms are the same: WooCommerce writes stock straight to
		// the database, and re-saving the product's terms is how a sale on live shows up here.
		// The note only names the terms when they really changed.
		self::touch_post( $object_id, '' !== (string) $taxonomy && ( $a !== $b || func_num_args() < 6 ) ? array( 'terms:' . $taxonomy ) : array() );
	}

	/**
	 * Record a change to a post.
	 *
	 * @param int      $post_id Post ID.
	 * @param string[] $notes   What changed (for the change log).
	 */
	public static function touch_post( $post_id, $notes = array() ) {
		if ( self::$suspended || isset( self::$deleting[ 'post:' . (int) $post_id ] ) ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! self::post_loggable( $post ) ) {
			return;
		}
		$sid   = LivePull_Ids::for_post( $post->ID );
		$notes = is_array( $notes ) ? $notes : array();
		// Its name too, so the change log can still say what it was after it's deleted.
		$notes[] = 'was:' . $post->post_type . ':' . self::post_name( $post );
		self::write( 'post', $sid, $post->ID, 'upsert', $notes );
	}

	public static function delete_post( $post_id ) {
		if ( self::$suspended ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! self::post_loggable( $post ) ) {
			return;
		}
		if ( 'trash' === $post->post_status && get_post_meta( $post->ID, LivePull_Config::GONE_KEY, true ) ) {
			// Live deleted it and a pull left it in the Bin: emptying the Bin changes nothing,
			// including the meta WordPress removes on the way out.
			self::$deleting[ 'post:' . (int) $post->ID ] = true;
			return;
		}
		$sid = LivePull_Ids::for_post( $post->ID, false ) ?: LivePull_Ids::post_formula( $post->ID, $post->post_type, $post->post_date );
		self::$deleting[ 'post:' . (int) $post->ID ] = true;
		self::$gone_posts[ (int) $post->ID ]         = $sid;
		if ( 'nav_menu_item' === $post->post_type ) {
			// WordPress removes a menu's links before the menu itself: count them for that row.
			foreach ( (array) wp_get_object_terms( $post->ID, 'nav_menu', array( 'fields' => 'ids' ) ) as $menu_id ) {
				if ( is_numeric( $menu_id ) ) {
					self::$menu_gone[ (int) $menu_id ] = ( isset( self::$menu_gone[ (int) $menu_id ] ) ? self::$menu_gone[ (int) $menu_id ] : 0 ) + 1;
				}
			}
		}
		// A copy as it is now, so it can be put back from the change log.
		$copy = 'attachment' === $post->post_type ? null : LivePull_Undo::snapshot( 'post', $post->ID );
		if ( $copy && 'nav_menu_item' === $post->post_type ) {
			LivePull_Undo::note_menu_item( $post->ID, $copy );
		}
		if ( $copy && 'product_variation' === $post->post_type && $post->post_parent ) {
			LivePull_Undo::note_child( $post->post_parent, $copy ); // Comes back with its product.
		}
		// What it was, since it won't be there to look up afterwards.
		$row = self::write( 'post', $sid, $post->ID, 'delete', array( 'was:' . $post->post_type . ':' . self::post_name( $post ) ) );
		LivePull_Undo::keep( $row, array_merge( array( $copy ), LivePull_Undo::children( $post->ID ) ), 'post', $sid );
	}

	/**
	 * A post's name for the change log. Menu items often have no title of their own (they show
	 * the linked page's), so theirs is the label the menu shows, plus which menu it's in.
	 */
	public static function post_name( $post ) {
		if ( 'nav_menu_item' !== $post->post_type ) {
			return wp_strip_all_tags( $post->post_title );
		}
		$label = wp_strip_all_tags( $post->post_title );
		if ( '' === $label && function_exists( 'wp_setup_nav_menu_item' ) ) {
			$item  = wp_setup_nav_menu_item( clone $post );
			$label = isset( $item->title ) ? wp_strip_all_tags( (string) $item->title ) : '';
		}
		static $names = array(); // Once per item per request: saving a big menu saves every item.
		if ( empty( $names[ $post->ID ] ) ) {
			// Not remembered while it has no menu: a new link is saved before it's put in its menu.
			$menus              = wp_get_object_terms( $post->ID, 'nav_menu', array( 'fields' => 'names' ) );
			$names[ $post->ID ] = ! is_wp_error( $menus ) && $menus ? ' (' . $menus[0] . ')' : '';
		}
		return $label . $names[ $post->ID ];
	}

	public static function untrashed_post( $post_id ) {
		delete_post_meta( $post_id, LivePull_Config::GONE_KEY );
	}

	public static function left_bin( $new, $old, $post ) {
		if ( 'trash' === $old && 'trash' !== $new && $post instanceof WP_Post ) {
			delete_post_meta( $post->ID, LivePull_Config::GONE_KEY );
		}
	}

	public static function post_meta_changed( $meta_id, $object_id, $meta_key ) {
		if ( self::$suspended || LivePull_Config::is_ignored_meta( $meta_key ) ) {
			return;
		}
		self::touch_post( $object_id, array( 'meta:' . $meta_key ) );
	}

	public static function dedupe_post_id( $meta_id, $object_id, $meta_key, $value ) {
		if ( LivePull_Config::META_KEY !== $meta_key || self::$suspended ) {
			return;
		}
		global $wpdb;
		$other = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id <> %d LIMIT 1",
				LivePull_Config::META_KEY,
				$value,
				$object_id
			)
		);
		if ( $other ) {
			$wpdb->update( $wpdb->postmeta, array( 'meta_value' => LivePull_Ids::fresh_id( 'post', $object_id, $value ) ), array( 'meta_id' => $meta_id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- writes one object's own meta rows (indexed by object ID).
			wp_cache_delete( $object_id, 'post_meta' );
		}
	}

	public static function duplicate_post_exclude( $list ) {
		$list   = is_array( $list ) ? $list : array();
		$list[] = LivePull_Config::META_KEY;
		return $list;
	}

	/* -------------------------------------------------------------- Options */

	/** Comments worth syncing: approved or awaiting approval, on content LivePull records. */
	public static function comment_syncable( $c ) {
		$c = get_comment( $c );
		if ( ! $c || in_array( $c->comment_type, array( 'order_note', 'webhook_delivery', 'action_log', 'note' ), true ) ) {
			return false;
		}
		$post = get_post( $c->comment_post_ID );
		return $post && LivePull_Config::recordable_post_type( $post->post_type );
	}

	public static function comment_saved( $comment_id ) {
		if ( self::$suspended ) {
			return;
		}
		$c = get_comment( $comment_id );
		if ( ! $c || ! self::comment_syncable( $c ) ) {
			return;
		}
		// Spam and trash count as gone; approving or un-approving keeps it.
		$gone = in_array( (string) $c->comment_approved, array( 'spam', 'trash', 'post-trashed' ), true );
		if ( $gone ) {
			// Only worth recording if it was ever offered to local sites (it has a sync ID).
			// New spam never is, so it adds nothing to the log.
			$sid = LivePull_Ids::for_comment( $c->comment_ID, false );
			if ( $sid ) {
				self::write( 'comment', $sid, (int) $c->comment_ID, 'delete' );
			}
			return;
		}
		self::write( 'comment', LivePull_Ids::for_comment( $c->comment_ID ), (int) $c->comment_ID, 'upsert', array( 'wp_insert_comment' === current_filter() ? 'added' : 'edit' ) );
	}

	public static function comment_deleted( $comment_id ) {
		if ( self::$suspended ) {
			return;
		}
		$sid = LivePull_Ids::for_comment( $comment_id, false );
		$c   = get_comment( $comment_id );
		if ( $c && isset( self::$deleting[ 'post:' . (int) $c->comment_post_ID ] ) && get_post_meta( (int) $c->comment_post_ID, LivePull_Config::GONE_KEY, true ) ) {
			return; // Its post is being emptied from the Bin after live deleted it: live's comments went with it.
		}
		if ( $sid ) {
			self::write( 'comment', $sid, (int) $comment_id, 'delete' );
		}
	}

	public static function option_added( $name, $value ) {
		if ( ! self::$suspended && null !== LivePull_Config::option_spec( $name ) ) {
			self::write( 'option', LivePull_Config::option_sid( $name ), 0, 'upsert' );
		}
	}

	public static function option_updated( $name, $old, $new ) {
		if ( self::$suspended ) {
			return;
		}
		$spec = LivePull_Config::option_spec( $name );
		if ( null === $spec ) {
			return;
		}
		if ( is_array( $spec ) ) {
			// Only log when one of the pulled sub-keys changed (e.g. menu locations, not every Customizer tweak).
			$changed = false;
			foreach ( $spec as $k ) {
				$a = is_array( $old ) && isset( $old[ $k ] ) ? $old[ $k ] : null;
				$b = is_array( $new ) && isset( $new[ $k ] ) ? $new[ $k ] : null;
				if ( $a != $b ) { // phpcs:ignore -- loose on purpose ("5" vs 5).
					$changed = true;
				}
			}
			if ( ! $changed ) {
				return;
			}
		}
		self::write( 'option', LivePull_Config::option_sid( $name ), 0, 'upsert' );
	}

	public static function option_deleted( $name ) {
		if ( ! self::$suspended && true === LivePull_Config::option_spec( $name ) ) {
			self::write( 'option', LivePull_Config::option_sid( $name ), 0, 'delete' );
		}
	}

	/* ---------------------------------------------------------------- Terms */

	public static function stamp_term( $term_id ) {
		if ( ! self::$suspended ) {
			LivePull_Ids::for_term( $term_id );
		}
	}

	public static function touch_term( $term_id ) {
		if ( self::$suspended || isset( self::$deleting[ 'term:' . (int) $term_id ] ) ) {
			return;
		}
		$term = get_term( $term_id );
		if ( ! $term || is_wp_error( $term ) || ! LivePull_Config::recordable_taxonomy( $term->taxonomy ) ) {
			return;
		}
		self::write( 'term', LivePull_Ids::for_term( $term->term_id ), $term->term_id, 'upsert', 'created_term' === current_filter() ? array( 'added' ) : array() );
	}

	public static function delete_term( $term_id ) {
		if ( self::$suspended ) {
			return;
		}
		$term = get_term( $term_id );
		if ( ! $term || is_wp_error( $term ) || ! LivePull_Config::recordable_taxonomy( $term->taxonomy ) ) {
			return;
		}
		$sid = LivePull_Ids::for_term( $term->term_id, false ) ?: LivePull_Ids::term_formula( $term->term_id, $term->taxonomy, $term->slug );
		self::$deleting[ 'term:' . (int) $term->term_id ] = true;
		self::$gone_terms[ (int) $term->term_id ] = $sid;
		$notes = array( 'was:' . $term->taxonomy . ':' . $term->name );
		$copy  = array( LivePull_Undo::snapshot( 'term', $term->term_id ) );
		if ( 'nav_menu' === $term->taxonomy ) {
			$gone    = isset( self::$menu_gone[ (int) $term->term_id ] ) ? self::$menu_gone[ (int) $term->term_id ] : 0;
			$notes[] = 'items:' . max( (int) $term->count, $gone ); // How many links went with it.
			$copy    = array_merge( $copy, LivePull_Undo::menu_items( $term->term_id ) ); // Put back with all its links.
		}
		$row = self::write( 'term', $sid, $term->term_id, 'delete', $notes );
		LivePull_Undo::keep( $row, $copy, 'term', $sid );
	}

	public static function term_meta_changed( $meta_id, $object_id, $meta_key ) {
		if ( self::$suspended || LivePull_Config::is_ignored_meta( $meta_key ) ) {
			return;
		}
		if ( self::$suspended || isset( self::$deleting[ 'term:' . (int) $object_id ] ) ) {
			return;
		}
		$term = get_term( $object_id );
		if ( $term && ! is_wp_error( $term ) && LivePull_Config::recordable_taxonomy( $term->taxonomy ) ) {
			self::write( 'term', LivePull_Ids::for_term( $term->term_id ), $term->term_id, 'upsert', array( 'meta:' . $meta_key ) );
		}
	}

	/* ---------------------------------------------------------------- Storage */

	/**
	 * Record a change. One "upsert" row per object per person per request is plenty: later
	 * changes in the same request only add to its note of what changed.
	 *
	 * @param string   $type      Object type.
	 * @param string   $sid       Sync ID.
	 * @param int      $object_id Object ID.
	 * @param string   $action    'upsert' or 'delete'.
	 * @param string[] $notes     What changed (see LivePull_Admin::change_text()).
	 * @return int The row's ID (0 if none was written).
	 */
	private static function write( $type, $sid, $object_id, $action, array $notes = array() ) {
		if ( ! $sid ) {
			return 0;
		}
		$key = $type . ':' . $sid . ':' . $action;
		$uid = (int) get_current_user_id();
		if ( 'upsert' === $action && ! $notes ) {
			$notes = array( 'edit' ); // Something changed, without a field to name.
		}
		if ( 'upsert' === $action && isset( self::$seen[ $key ][ $uid ] ) ) {
			list( $row_id, $had ) = self::$seen[ $key ][ $uid ];
			$all = array_values( array_unique( array_merge( $had, $notes ) ) );
			if ( $row_id && self::detail( $all ) !== self::detail( $had ) ) {
				global $wpdb;
				$quiet = $wpdb->suppress_errors( true );
				$wpdb->update( LivePull_Config::table(), array( 'detail' => self::detail( $all ) ), array( 'id' => $row_id ), array( '%s' ), array( '%d' ) );
				$wpdb->suppress_errors( $quiet );
			}
			self::$seen[ $key ][ $uid ] = array( $row_id, $all );
			return (int) $row_id;
		}
		$notes                      = array_values( array_unique( $notes ) );
		$row_id                     = self::insert( $type, $sid, $object_id, $action, 'local', $notes );
		self::$seen[ $key ][ $uid ] = array( $row_id, $notes );
		return $row_id;
	}

	/** The first $bytes bytes of $text, never cutting a character in two (the database would refuse it). */
	public static function cut( $text, $bytes ) {
		$text = (string) $text;
		if ( strlen( $text ) <= $bytes ) {
			return $text;
		}
		if ( function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $text, 0, $bytes, 'UTF-8' );
		}
		$out = substr( $text, 0, $bytes );
		return preg_replace( '/[\x80-\xBF]*[\xC0-\xFF]?$/', '', $out ); // Drop a partly cut character.
	}

	/** Notes joined for the detail column, cut to fit. */
	private static function detail( array $notes ) {
		$out = '';
		foreach ( $notes as $n ) {
			$n    = str_replace( array( "\n", "\r", '|' ), ' ', (string) $n );
			$next = '' === $out ? $n : $out . '|' . $n;
			if ( strlen( $next ) > self::DETAIL_MAX ) {
				return '' === $out ? self::cut( $n, self::DETAIL_MAX - 4 ) . '|…' : $out . '|…';
			}
			$out = $next;
		}
		return $out;
	}

	/**
	 * Also used by the importer to record "synced" markers.
	 *
	 * @return int The new row's ID (0 if it couldn't be written).
	 */
	public static function insert( $type, $sid, $object_id, $action, $source, array $notes = array() ) {
		global $wpdb;
		if ( 'sync' === $source ) {
			// After a sync marker, the next local change to this object must be recorded again.
			unset( self::$seen[ $type . ':' . $sid . ':upsert' ] );
		}
		if ( get_option( 'livepull_version' ) !== LivePull_Config::VERSION ) {
			LivePull_Config::install();
		}
		$row = array(
			'object_type' => $type,
			'sync_id'     => $sid,
			'object_id'   => (int) $object_id,
			'action'      => $action,
			'source'      => $source,
			// Who made the change: someone who can edit (a visitor or customer whose action changed
			// something, e.g. stock, isn't an "editor"). 0: automatic (scheduled tasks, the terminal without --user).
			'user_id'     => current_user_can( 'edit_posts' ) ? (int) get_current_user_id() : 0,
			'created_at'  => current_time( 'mysql', true ),
			'detail'      => self::detail( $notes ),
		);
		$fmt   = array( '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s' );
		$quiet = $wpdb->suppress_errors( true ); // An older table is fixed below, not shown as an error.
		$ok    = $wpdb->insert( LivePull_Config::table(), $row, $fmt );
		$wpdb->suppress_errors( $quiet );
		if ( false === $ok && false !== stripos( (string) $wpdb->last_error, 'Unknown column' ) ) {
			// The table is from an older LivePull (e.g. copied from live): bring it up to date once.
			LivePull_Config::install( false );
			$ok = $wpdb->insert( LivePull_Config::table(), $row, $fmt );
		}
		if ( false === $ok && '' !== $row['detail'] ) {
			// The note can't be stored (e.g. characters an older table can't hold): the change
			// itself must still be recorded, since pulls and pushes depend on it.
			$row['detail'] = '';
			$quiet         = $wpdb->suppress_errors( true );
			$ok            = $wpdb->insert( LivePull_Config::table(), $row, $fmt );
			$wpdb->suppress_errors( $quiet );
		}
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}
}
