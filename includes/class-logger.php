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
	private static $seen      = array();
	private static $deleting  = array(); // Objects being deleted: their meta clean-up isn't an "edit".

	public static function init() {
		// Make sure pre-existing content is stamped from its ORIGINAL data before an edit changes it.
		add_action( 'pre_post_update', array( __CLASS__, 'stamp_post' ), 1 );
		add_action( 'edit_terms', array( __CLASS__, 'stamp_term' ), 1 );

		add_action( 'save_post', array( __CLASS__, 'touch_post' ), 999 );
		add_action( 'add_attachment', array( __CLASS__, 'touch_post' ), 999 );
		add_action( 'edit_attachment', array( __CLASS__, 'touch_post' ), 999 );
		add_action( 'set_object_terms', array( __CLASS__, 'touch_post' ), 999 );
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

	public static function touch_post( $post_id ) {
		if ( self::$suspended || isset( self::$deleting[ 'post:' . (int) $post_id ] ) ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! self::post_loggable( $post ) ) {
			return;
		}
		$sid = LivePull_Ids::for_post( $post->ID );
		self::write( 'post', $sid, $post->ID, 'upsert' );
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
		self::write( 'post', $sid, $post->ID, 'delete' );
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
		self::touch_post( $object_id );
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
		self::write( 'comment', LivePull_Ids::for_comment( $c->comment_ID ), (int) $c->comment_ID, 'upsert' );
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
		self::write( 'term', LivePull_Ids::for_term( $term->term_id ), $term->term_id, 'upsert' );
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
		self::write( 'term', $sid, $term->term_id, 'delete' );
	}

	public static function term_meta_changed( $meta_id, $object_id, $meta_key ) {
		if ( self::$suspended || LivePull_Config::is_ignored_meta( $meta_key ) ) {
			return;
		}
		self::touch_term( $object_id );
	}

	/* ---------------------------------------------------------------- Storage */

	private static function write( $type, $sid, $object_id, $action ) {
		if ( ! $sid ) {
			return;
		}
		// One "upsert" row per object per person per request is plenty.
		$key = $type . ':' . $sid . ':' . $action;
		$uid = (int) get_current_user_id();
		if ( 'upsert' === $action && isset( self::$seen[ $key ][ $uid ] ) ) {
			return;
		}
		self::$seen[ $key ][ $uid ] = true;
		self::insert( $type, $sid, $object_id, $action, 'local' );
	}

	/** Also used by the importer to record "synced" markers. */
	public static function insert( $type, $sid, $object_id, $action, $source ) {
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
		);
		$quiet = $wpdb->suppress_errors( true ); // An older table is fixed below, not shown as an error.
		$ok    = $wpdb->insert( LivePull_Config::table(), $row, array( '%s', '%s', '%d', '%s', '%s', '%d', '%s' ) );
		$wpdb->suppress_errors( $quiet );
		if ( false === $ok && false !== stripos( (string) $wpdb->last_error, 'user_id' ) ) {
			// The table is from an older LivePull (e.g. copied from live): bring it up to date once.
			LivePull_Config::install( false );
			$wpdb->insert( LivePull_Config::table(), $row, array( '%s', '%s', '%d', '%s', '%s', '%d', '%s' ) );
		}
	}
}
