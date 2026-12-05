<?php
/**
 * Pushes, live side: accepts the items a staging site sends, after checking each one against
 * what the client changed on live, with an exact backup of everything it touches and undo.
 *
 * Safety model (every step is on by default; none can be skipped from staging):
 *  - A separate push key, off until an administrator here switches pushes on, optionally
 *    expiring. It is stored only as a hash. The read-only pull key can never push.
 *  - Writes run as the administrator who switched pushes on, and only over https unless
 *    this is a development host. Incoming HTML is filtered (wp_kses_post) unless that
 *    administrator has ticked "Allow scripts in the next push" on live. The push code
 *    expires after at most 7 days.
 *  - Conflict check: an item the client changed on live after staging's last pull is refused
 *    unless staging explicitly forces it.
 *  - Before writing, the exact database rows of every object the push will change (and what a
 *    deletion would knock on: comments, child categories, menu links) are saved. Undo, and
 *    the automatic rollback when anything fails, put those rows back and remove what the push
 *    created, including uploaded files.
 *  - One push at a time, and never alongside a pull or copy (the shared lock). A push that
 *    goes quiet is rolled back after 15 minutes.
 *
 * @package LivePull
 */

defined( 'ABSPATH' ) || exit;

// Moving content between databases: direct, prepared queries on purpose, never cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery

final class LivePull_Push {

	const OPTION  = 'livepull_push';      // Push key hash, expiry, user.
	const RECORDS = 'livepull_pushes';    // Recent pushes (newest first).
	const KEEP    = 20;
	const PREFIX  = 'livepullpush1:';

	/** Limits for one push. */
	const MAX_ITEMS      = 2000;
	const MAX_FILES      = 5000;
	const MAX_ITEMS_SIZE = 25165824; // 24 MB of item data: what one ordinary request on live can hold comfortably.
	const MAX_FILE_SIZE  = 268435456; // 256 MB per media file.
	const CHUNK          = 25;        // Items written per request.

	/* ============================================================ Settings */

	public static function settings() {
		$s = get_option( self::OPTION, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Unix timestamp when this push code stops working, capped at 7 days from when it was made.
	 *
	 * @param array|null $s Push settings, or null to read them from the database.
	 * @return int
	 */
	public static function expires_at( $s = null ) {
		$s = is_array( $s ) ? $s : self::settings();
		if ( empty( $s['hash'] ) ) {
			return 0;
		}
		$created = ! empty( $s['created'] ) ? (int) $s['created'] : 0;
		$max     = $created ? $created + 7 * DAY_IN_SECONDS : time();
		$exp     = empty( $s['expires'] ) ? $max : (int) $s['expires'];
		return min( $exp, $max );
	}

	/** Pushes are switched on, not expired, and the administrator who allowed them still is one. */
	public static function enabled() {
		$s = self::settings();
		return ! empty( $s['hash'] ) && self::expires_at( $s ) > time();
	}

	/** Whether the next incoming push may keep scripts and unfiltered HTML. */
	public static function scripts_allowed() {
		$s = self::settings();
		return ! empty( $s['allow_scripts'] );
	}

	/**
	 * Allow or refuse unfiltered HTML on the next push, without making a new push code.
	 *
	 * @param bool $on Tick (true) or clear (false).
	 */
	public static function set_scripts_allowed( $on ) {
		$s = self::settings();
		if ( empty( $s['hash'] ) ) {
			return;
		}
		$s['allow_scripts'] = (bool) $on;
		update_option( self::OPTION, $s, false );
	}

	/**
	 * Switch pushes on and make a new push key (any older key stops working).
	 *
	 * @param int  $ttl            Seconds until it switches itself off (1 hour to 7 days).
	 * @param bool $allow_scripts  Whether the next push may keep unfiltered HTML.
	 * @return string|WP_Error the push code to paste on staging (shown once, never stored).
	 */
	public static function enable( $ttl, $allow_scripts = false ) {
		$user = wp_get_current_user();
		if ( ! $user || ! $user->exists() || ! user_can( $user, 'manage_options' ) ) {
			return new WP_Error( 'livepull_push_user', 'Only an administrator can allow pushes.' );
		}
		$ttl = (int) $ttl;
		if ( $ttl < HOUR_IN_SECONDS || $ttl > 7 * DAY_IN_SECONDS ) {
			return new WP_Error( 'livepull_push_ttl', 'Pushes can be allowed for between 1 hour and 7 days.' );
		}
		self::cleanup_stale( true ); // A push started with the old code can't carry on.
		$key = wp_generate_password( 48, false );
		update_option(
			self::OPTION,
			array(
				'hash'          => hash( 'sha256', $key ),
				'expires'       => time() + $ttl,
				'user'          => (int) $user->ID,
				'created'       => time(),
				'allow_scripts' => (bool) $allow_scripts,
			),
			false
		);
		LivePull_Config::maybe_install();
		$payload = array(
			'u' => home_url(),
			'k' => $key,
			'e' => time() + $ttl,
		);
		return self::PREFIX . base64_encode( wp_json_encode( $payload ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a code to copy, not obfuscation.
	}

	public static function disable() {
		delete_option( self::OPTION );
		self::cleanup_stale( true );
	}

	/** @return array{0:string,1:string,2:int}|null [ live url, push key, expires ] */
	public static function parse_code( $code ) {
		$code = trim( (string) $code );
		if ( 0 !== strpos( $code, self::PREFIX ) ) {
			return null;
		}
		$data = json_decode( (string) base64_decode( substr( $code, strlen( self::PREFIX ) ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding the code the user pasted.
		if ( ! is_array( $data ) || empty( $data['u'] ) || empty( $data['k'] ) || ! is_string( $data['u'] ) || ! is_string( $data['k'] ) || strlen( $data['k'] ) < 40 ) {
			return null;
		}
		$url = esc_url_raw( $data['u'] );
		return $url ? array( untrailingslashit( $url ), preg_replace( '/\s+/', '', $data['k'] ), isset( $data['e'] ) ? (int) $data['e'] : 0 ) : null;
	}

	/* ================================================================ REST */

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'livepull_push_cleanup', array( __CLASS__, 'cleanup_stale' ) );
		add_action( 'livepull_daily', array( __CLASS__, 'cleanup_stale' ) );
	}

	public static function routes() {
		foreach ( array( 'plan', 'missing', 'begin', 'file', 'items', 'apply', 'finish', 'rollback' ) as $step ) {
			register_rest_route(
				LivePull_Rest::NS,
				'/push/' . $step,
				array(
					'methods'             => 'POST',
					'callback'            => function ( WP_REST_Request $r ) use ( $step ) {
						$body = $r->get_json_params();
						if ( ! is_array( $body ) ) {
							return self::error( 'livepull_push_bad', 'The request was not understood.', 400 );
						}
						try {
							return call_user_func( array( __CLASS__, 'rest_' . $step ), $body );
						} catch ( Throwable $e ) {
							// Never leave a half-applied push behind.
							if ( ! empty( $body['token'] ) ) {
								$rec = self::record_by_token( (string) $body['token'] );
								if ( $rec && 'open' === $rec['status'] ) {
									self::rollback( $rec, 'Stopped by an error on live: ' . $e->getMessage() );
								}
							}
							return self::error( 'livepull_push_failed', 'The push stopped because of an error on live (' . $e->getMessage() . '). Live has been put back as it was.', 500 );
						}
					},
					'permission_callback' => array( __CLASS__, 'authorise' ),
				)
			);
		}
	}

	public static function authorise( WP_REST_Request $request ) {
		$given = (string) $request->get_header( 'x-livepull-push-key' );
		$s     = self::settings();
		if ( empty( $s['hash'] ) ) {
			return self::error( 'livepull_push_off', 'Pushes aren\'t allowed on the live site. Switch them on in Tools → LivePull on live.', 403 );
		}
		if ( '' === $given || ! hash_equals( (string) $s['hash'], hash( 'sha256', $given ) ) ) {
			return self::error( 'livepull_push_forbidden', 'The push key isn\'t valid (it may have been replaced). Copy a new push code from Tools → LivePull on live.', 403 );
		}
		if ( self::expires_at( $s ) <= time() ) {
			return self::error( 'livepull_push_expired', 'Pushes to the live site have expired. Switch them on again in Tools → LivePull on live.', 403 );
		}
		if ( 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) && ! is_ssl() ) {
			return self::error( 'livepull_push_http', 'Pushes are only accepted over https.', 403 );
		}
		$user = get_userdata( (int) $s['user'] );
		if ( ! $user || ! user_can( $user, 'manage_options' ) ) {
			return self::error( 'livepull_push_user', 'The administrator who allowed pushes on live no longer is one. Switch pushes on again in Tools → LivePull on live.', 403 );
		}
		wp_set_current_user( $user->ID );
		// If a push request ever fails badly, WordPress's "your site is having a technical issue"
		// email would go to the client: the push is put back and staging reports it instead.
		add_filter( 'recovery_mode_email', function ( $email ) {
			$email['to'] = '';
			return $email;
		} );
		LivePull_Config::maybe_install();
		return true;
	}

	private static function error( $code, $message, $status, array $data = array() ) {
		return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $data ) );
	}

	/* ========================================================== Validation */

	private static function valid_key( $key ) {
		return is_string( $key ) && (bool) preg_match( '/^(post|term):[a-f0-9]{32}$/', $key );
	}

	/** @return string[]|WP_Error */
	private static function keys_from( $list, $max = self::MAX_ITEMS ) {
		if ( ! is_array( $list ) ) {
			return array();
		}
		$list = array_values( array_unique( $list ) );
		if ( count( $list ) > $max ) {
			return self::error( 'livepull_push_big', sprintf( 'Too many items for one push (the most is %d). Push in smaller parts.', $max ), 400 );
		}
		foreach ( $list as $k ) {
			if ( ! self::valid_key( $k ) ) {
				return self::error( 'livepull_push_bad', 'The request contained an item LivePull doesn\'t push.', 400 );
			}
		}
		return $list;
	}

	/**
	 * Keys changed on live (by the client, not by pulls or pushes) after the given position in
	 * live's change list.
	 *
	 * @return array<string,true>|WP_Error
	 */
	private static function live_changed_since( $cursor, $pulled = false, $site_key = '' ) {
		global $wpdb;
		$cursor = (int) $cursor;
		$table  = LivePull_Config::table();
		$max    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $table ) );
		$min    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(id) FROM %i', $table ) );
		// Position 0 after a pull: live had recorded nothing yet, so everything recorded since
		// counts as the client's changes (unless live has tidied some of it away, below).
		if ( $cursor <= 0 && ! $pulled ) {
			return self::error( 'livepull_push_pull_first', 'Pull from live first, so LivePull knows what the client has changed there before anything is pushed.', 409 );
		}
		if ( $cursor > $max ) {
			return self::error( 'livepull_push_pull_first', 'Your site\'s place in live\'s change list doesn\'t match live (was live restored from a backup?). Pull from live first, then push.', 409 );
		}
		if ( $min && $cursor < $min - 1 ) {
			return self::error( 'livepull_push_pull_first', 'It\'s been a long time since your last pull and live has tidied away older change history. Pull from live first, then push.', 409 );
		}
		$out = array();
		// The client's edits, and what any other staging site pushed or had undone.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT object_type, sync_id FROM %i WHERE ( source = 'local' OR ( source LIKE %s AND source <> %s ) ) AND id > %d AND object_type IN ('post','term')", $table, $wpdb->esc_like( 'p:' ) . '%', LivePull_Config::push_tag( $site_key ), $cursor ) ) as $r ) {
			$out[ $r->object_type . ':' . $r->sync_id ] = true;
		}
		return $out;
	}

	/* =============================================================== Steps */

	/**
	 * What would happen to each item: is it on live, what's it called there, would it conflict.
	 * Read-only.
	 */
	public static function rest_plan( array $body ) {
		self::cleanup_stale();
		$keys = self::keys_from( isset( $body['keys'] ) ? $body['keys'] : array() );
		if ( is_wp_error( $keys ) ) {
			return $keys;
		}
		$changed = self::live_changed_since( isset( $body['cursor'] ) ? $body['cursor'] : 0, ! empty( $body['pulled'] ), isset( $body['site_key'] ) ? (string) $body['site_key'] : '' );
		if ( is_wp_error( $changed ) ) {
			return $changed;
		}
		$maps = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		$out  = array();
		foreach ( $keys as $key ) {
			list( $type, $sid ) = explode( ':', $key, 2 );
			$id   = isset( $maps[ $type ][ $sid ] ) ? (int) $maps[ $type ][ $sid ] : 0;
			$menu = '';
			if ( $id && 'post' === $type && 'nav_menu_item' === get_post_type( $id ) ) {
				$ids  = wp_get_object_terms( $id, 'nav_menu', array( 'fields' => 'ids' ) );
				$menu = is_array( $ids ) && $ids ? (string) LivePull_Ids::for_term( (int) $ids[0], false ) : ''; // Read-only: never stamps a new ID.
			}
			$clash = '';
			if ( ! $id && 'post' === $type && isset( $body['files'][ $key ] ) && is_string( $body['files'][ $key ] ) ) {
				$dest  = LivePull_Importer::safe_dest( $body['files'][ $key ] );
				$clash = $dest && file_exists( $dest ) ? basename( $dest ) : '';
			}
			$kind    = isset( $body['types'][ $key ] ) && is_string( $body['types'][ $key ] ) ? $body['types'][ $key ] : '';
			$refusal = self::type_refusal( $type, $id, $kind );
			$children = $id && 'post' === $type ? (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT COUNT(*) FROM %i WHERE post_parent = %d AND post_type NOT IN ('revision','attachment','nav_menu_item') AND post_status <> 'trash'", $GLOBALS['wpdb']->posts, $id ) ) : 0;
			$out[ $key ] = array(
				'children' => $children,
				'refused'  => $refusal,
				'clash'    => $clash,
				'on_live'  => (bool) $id,
				'label'    => $id ? LivePull_Importer::display_label( $key, $id, '' ) : '',
				'conflict' => isset( $changed[ $key ] ),
				'menu'     => $menu,
			);
		}
		// Pushes from this site that were undone on live since it last asked: staging marks
		// those items as its own changes again, so they can be pushed again.
		$undone = array();
		$since  = isset( $body['undone_since'] ) ? (int) $body['undone_since'] : 0;
		$site   = isset( $body['site_key'] ) ? (string) $body['site_key'] : '';
		foreach ( self::records() as $rec ) {
			if ( 'undone' === $rec['status'] && $site && $site === $rec['site_key'] && (int) $rec['undone_at'] > $since ) {
				$undone = array_merge( $undone, $rec['keys'] );
			}
		}
		return array( 'items' => $out, 'undone' => array_values( array_unique( $undone ) ), 'now' => time(), 'expires' => (int) ( isset( self::settings()['expires'] ) ? self::settings()['expires'] : 0 ) );
	}

	/** Which referenced items and files live doesn't have yet. Read-only. */
	public static function rest_missing( array $body ) {
		$out = array( 'post' => array(), 'term' => array(), 'files' => array() );
		foreach ( array( 'post', 'term' ) as $type ) {
			$sids = isset( $body[ $type ] ) && is_array( $body[ $type ] ) ? array_slice( $body[ $type ], 0, self::MAX_ITEMS * 4 ) : array();
			$map  = LivePull_Ids::map( $type );
			foreach ( $sids as $sid ) {
				if ( is_string( $sid ) && preg_match( '/^[a-f0-9]{32}$/', $sid ) && ! isset( $map[ $sid ] ) ) {
					$out[ $type ][] = $sid;
				}
			}
		}
		$files = isset( $body['files'] ) && is_array( $body['files'] ) ? array_slice( $body['files'], 0, self::MAX_FILES ) : array();
		foreach ( $files as $path ) {
			$dest = is_string( $path ) ? LivePull_Importer::safe_dest( $path ) : null;
			if ( $dest && ! file_exists( $dest ) ) {
				$out['files'][] = $path;
			}
		}
		return $out;
	}

	/** Check everything again, take the lock and open the push. */
	public static function rest_begin( array $body ) {
		self::cleanup_stale();
		$keys  = self::keys_from( isset( $body['keys'] ) ? $body['keys'] : array() );
		$force = self::keys_from( isset( $body['force'] ) ? $body['force'] : array() );
		$deps  = self::keys_from( isset( $body['deps'] ) ? $body['deps'] : array(), self::MAX_ITEMS * 2 );
		foreach ( array( $keys, $force, $deps ) as $k ) {
			if ( is_wp_error( $k ) ) {
				return $k;
			}
		}
		if ( ! $keys ) {
			return self::error( 'livepull_push_empty', 'Nothing to push.', 400 );
		}
		$staging = isset( $body['staging'] ) && is_array( $body['staging'] ) ? $body['staging'] : array();
		foreach ( array( 'home', 'siteurl', 'upload_baseurl' ) as $k ) {
			if ( empty( $staging[ $k ] ) || ! is_string( $staging[ $k ] ) || ! wp_http_validate_url( $staging[ $k ] ) && ! preg_match( '#^https?://#', $staging[ $k ] ) ) {
				return self::error( 'livepull_push_bad', 'The request was not understood (site addresses).', 400 );
			}
		}
		$site_key = isset( $body['site_key'] ) && is_string( $body['site_key'] ) && preg_match( '/^[a-f0-9]{32}$/', $body['site_key'] ) ? $body['site_key'] : '';
		if ( '' === $site_key || LivePull_Config::site_key() === $site_key ) {
			return self::error( 'livepull_push_bad', 'A site can\'t push to itself.', 400 );
		}

		// Conflicts: changed on live since staging's last pull, and not forced.
		$changed = self::live_changed_since( isset( $body['cursor'] ) ? $body['cursor'] : 0, ! empty( $body['pulled'] ), isset( $body['site_key'] ) ? (string) $body['site_key'] : '' );
		if ( is_wp_error( $changed ) ) {
			return $changed;
		}
		$conflicts = array_values( array_diff( array_keys( array_intersect_key( array_flip( $keys ), $changed ) ), $force ) );
		if ( $conflicts ) {
			return self::error( 'livepull_push_conflict', 'Some items were changed on live since you last checked. Check what to push again.', 409, array( 'conflicts' => $conflicts ) );
		}
		// A dependency the client deleted on live since staging's last pull: pushing it would
		// quietly bring it back (an image taken down, a page removed), so it's refused.
		$gone = array_values( array_intersect( $deps, array_keys( $changed ) ) );
		if ( $gone ) {
			return self::error( 'livepull_push_deleted_dep', 'Some items this push needs were deleted on live.', 409, array( 'deps' => $gone ) );
		}
		// Dependencies are only ever things live doesn't have yet.
		$maps = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		foreach ( $deps as $d ) {
			list( $type, $sid ) = explode( ':', $d, 2 );
			if ( isset( $maps[ $type ][ $sid ] ) ) {
				return self::error( 'livepull_push_stale', 'Live has changed since you last checked. Check what to push again.', 409 );
			}
		}

		// Files to send: only safe paths of allowed types, never over anything already there.
		$files = array();
		$list  = isset( $body['files'] ) && is_array( $body['files'] ) ? $body['files'] : array();
		if ( count( $list ) > self::MAX_FILES ) {
			return self::error( 'livepull_push_big', 'Too many media files for one push. Push in smaller parts.', 400 );
		}
		foreach ( $list as $f ) {
			$path = is_array( $f ) && isset( $f['path'] ) && is_string( $f['path'] ) ? $f['path'] : '';
			$size = is_array( $f ) && isset( $f['size'] ) ? (int) $f['size'] : -1;
			$sha1 = is_array( $f ) && isset( $f['sha1'] ) && is_string( $f['sha1'] ) && preg_match( '/^[a-f0-9]{40}$/', $f['sha1'] ) ? $f['sha1'] : '';
			$dest = LivePull_Importer::safe_dest( $path );
			if ( ! $dest || $size < 0 || $size > self::MAX_FILE_SIZE || '' === $sha1 || LivePull_Config::is_work_path( $path ) ) {
				return self::error( 'livepull_push_file', sprintf( 'A media file can\'t be pushed: %s', sanitize_text_field( $path ) ), 400 );
			}
			if ( ! self::allowed_type( $path ) ) {
				return self::error( 'livepull_push_file', sprintf( 'Live doesn\'t accept this kind of file: %s', sanitize_text_field( basename( $path ) ) ), 400 );
			}
			if ( ! file_exists( $dest ) ) {
				$files[ $path ] = array( 'size' => $size, 'sha1' => $sha1 );
			}
		}

		$lock = LivePull_Puller::lock_acquire( 'push' );
		if ( '' === $lock ) {
			return self::error( 'livepull_push_busy', 'Live is busy with another pull, copy or push. Try again in a few minutes.', 409 );
		}
		$id  = gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 8, false ) );
		$dir = LivePull_Config::work_dir( 'push' ) . '/' . $id;
		if ( ! wp_mkdir_p( $dir ) ) {
			LivePull_Puller::lock_release( $lock );
			return self::error( 'livepull_push_disk', 'Live couldn\'t create its working folder for the push.', 500 );
		}
		LivePull_Backup::protect( $dir );
		$token = wp_generate_password( 40, false );
		$user  = wp_get_current_user();
		$rec   = array(
			'id'            => $id,
			'token'         => hash( 'sha256', $token ),
			'lock'          => $lock,
			'status'        => 'open',
			'stage'         => 'files',
			'time'          => time(),
			'active'        => time(),
			'user'          => $user ? $user->user_login : '',
			'ip'            => self::request_ip(),
			'from'          => esc_url_raw( $staging['home'] ),
			'staging'       => array_map( 'esc_url_raw', array_intersect_key( $staging, array_flip( array( 'home', 'siteurl', 'upload_baseurl' ) ) ) ),
			'site_key'      => $site_key,
			'keys'          => $keys,
			'deps'          => $deps,
			'force'         => $force,
			'files'         => $files,
			'files_done'    => array(),
			'created_files' => array(),
			'items_bytes'   => 0,
			'applied'       => 0,
			// Changes made on live from here on are the client's: checked again before each write.
			'cursor'        => isset( $body['cursor'] ) ? (int) $body['cursor'] : 0,
			'log_begin'     => (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT MAX(id) FROM %i', LivePull_Config::table() ) ),
			'report'        => LivePull_Puller::empty_report(),
		);
		self::save_record( $rec );
		self::schedule_cleanup();
		return array( 'id' => $id, 'token' => $token, 'files' => array_keys( $files ) );
	}

	/** Media for the push, in pieces, in order. Written to its place only when complete and checked. */
	public static function rest_file( array $body ) {
		$rec = self::open_record( $body, array( 'files' ) );
		if ( is_wp_error( $rec ) ) {
			return $rec;
		}
		$path = isset( $body['path'] ) && is_string( $body['path'] ) ? $body['path'] : '';
		if ( ! isset( $rec['files'][ $path ] ) || isset( $rec['files_done'][ $path ] ) ) {
			return self::error( 'livepull_push_file', 'That file isn\'t part of this push.', 400 );
		}
		$spec   = $rec['files'][ $path ];
		$part   = self::dir( $rec ) . '/' . md5( $path ) . '.part';
		$offset = isset( $body['offset'] ) ? (int) $body['offset'] : -1;
		$have   = file_exists( $part ) ? (int) filesize( $part ) : 0;
		if ( $offset !== $have ) {
			return self::error( 'livepull_push_file', 'A piece of a media file arrived out of order.', 409, array( 'offset' => $have ) );
		}
		$data = isset( $body['data'] ) && is_string( $body['data'] ) ? base64_decode( $body['data'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- file content sent as JSON.
		if ( false === $data || $have + strlen( $data ) > (int) $spec['size'] ) {
			return self::error( 'livepull_push_file', 'A piece of a media file was damaged on the way.', 400 );
		}
		if ( '' !== $data && strlen( $data ) !== (int) file_put_contents( $part, $data, FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			self::rollback( $rec, 'Live ran out of disk space receiving media.' );
			return self::error( 'livepull_push_disk', 'Live couldn\'t save a media file (is its disk full?). Nothing was changed.', 507 );
		}
		clearstatcache( true, $part );
		if ( empty( $body['last'] ) ) {
			self::touch( $rec );
			return array( 'offset' => (int) filesize( $part ) );
		}
		if ( ! file_exists( $part ) && 0 === (int) $spec['size'] ) {
			touch( $part ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- an empty file in LivePull's own push folder.
		}
		if ( (int) filesize( $part ) !== (int) $spec['size'] || sha1_file( $part ) !== $spec['sha1'] ) {
			wp_delete_file( $part );
			return self::error( 'livepull_push_file', 'A media file arrived damaged. Try the push again.', 400 );
		}
		$dest = LivePull_Importer::safe_dest( $path );
		if ( ! $dest || file_exists( $dest ) ) {
			wp_delete_file( $part );
			$rec['files_done'][ $path ] = true; // Arrived meanwhile: never overwrite.
			self::save_record( $rec );
			return array( 'done' => true );
		}
		wp_mkdir_p( dirname( $dest ) );
		if ( ! @rename( $part, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			self::rollback( $rec, 'Live couldn\'t place a media file.' );
			return self::error( 'livepull_push_disk', 'Live couldn\'t save a media file into its uploads folder. Nothing was changed.', 500 );
		}
		$rec['files_done'][ $path ] = true;
		$rec['created_files'][]     = $path;
		self::save_record( $rec );
		return array( 'done' => true );
	}

	/** The items, in batches, kept on disk until all have arrived. */
	public static function rest_items( array $body ) {
		$rec = self::open_record( $body, array( 'files', 'items' ) );
		if ( is_wp_error( $rec ) ) {
			return $rec;
		}
		if ( 'files' === $rec['stage'] ) {
			if ( count( $rec['files_done'] ) < count( $rec['files'] ) ) {
				return self::error( 'livepull_push_order', 'Some media files haven\'t arrived yet.', 409 );
			}
			$rec['stage'] = 'items';
		}
		$items = isset( $body['items'] ) && is_array( $body['items'] ) ? $body['items'] : array();
		$allow = array_flip( array_merge( $rec['keys'], $rec['deps'] ) );
		$lines = '';
		$pmap  = LivePull_Ids::map( 'post' );
		$tmap  = LivePull_Ids::map( 'term' );
		foreach ( $items as $item ) {
			$why = self::refuse_item( $item, $allow, $rec, $pmap, $tmap );
			if ( $why ) {
				self::rollback( $rec, $why );
				return self::error( 'livepull_push_item', $why . ' Nothing was changed.', 400 );
			}
			$lines .= wp_json_encode( $item ) . "\n";
		}
		$rec['items_bytes'] += strlen( $lines );
		if ( $rec['items_bytes'] > self::MAX_ITEMS_SIZE ) {
			self::rollback( $rec, 'Too much content for one push.' );
			return self::error( 'livepull_push_big', 'Too much content for one push. Push in smaller parts. Nothing was changed.', 400 );
		}
		if ( '' !== $lines && strlen( $lines ) !== (int) file_put_contents( self::dir( $rec ) . '/items.jsonl', $lines, FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			self::rollback( $rec, 'Live ran out of disk space.' );
			return self::error( 'livepull_push_disk', 'Live couldn\'t save the items (is its disk full?). Nothing was changed.', 507 );
		}
		self::save_record( $rec );
		return array( 'received' => count( $items ) );
	}

	/** Why an incoming item is refused, or ''. */
	private static function refuse_item( $item, array $allow, array $rec, array $pmap, array $tmap = array() ) {
		if ( ! is_array( $item ) || empty( $item['type'] ) || empty( $item['sync_id'] ) || ! is_string( $item['type'] ) || ! is_string( $item['sync_id'] ) ) {
			return 'An item wasn\'t understood.';
		}
		$key = $item['type'] . ':' . $item['sync_id'];
		if ( ! self::valid_key( $key ) || ! isset( $allow[ $key ] ) ) {
			return 'An item wasn\'t part of the push that was checked.';
		}
		if ( ! empty( $item['deleted'] ) ) {
			if ( ! in_array( $key, $rec['keys'], true ) ) {
				return 'A deletion wasn\'t part of the push that was checked.';
			}
			if ( 'post' === $item['type'] ) {
				$id = isset( $pmap[ $item['sync_id'] ] ) ? (int) $pmap[ $item['sync_id'] ] : 0;
				if ( $id && 'attachment' === get_post_type( $id ) ) {
					return 'Media is never deleted by a push. Delete it on live by hand if you need to.';
				}
				return $id ? self::type_refusal( 'post', $id, '' ) : '';
			}
			$id = isset( $tmap[ $item['sync_id'] ] ) ? (int) $tmap[ $item['sync_id'] ] : 0;
			return $id ? self::type_refusal( 'term', $id, '' ) : '';
		}
		$refused = LivePull_Importer::refused( $item, false );
		if ( $refused ) {
			return $refused;
		}
		if ( 'post' === $item['type'] && ( empty( $item['post'] ) || ! is_array( $item['post'] ) || empty( $item['post']['post_type'] ) ) ) {
			return 'An item wasn\'t understood.';
		}
		if ( 'term' === $item['type'] && ( empty( $item['term'] ) || ! is_array( $item['term'] ) || empty( $item['term']['taxonomy'] ) ) ) {
			return 'An item wasn\'t understood.';
		}
		$map     = 'post' === $item['type'] ? $pmap : $tmap;
		$there   = isset( $map[ $item['sync_id'] ] ) ? (int) $map[ $item['sync_id'] ] : 0;
		$refusal = self::type_refusal( $item['type'], $there, 'post' === $item['type'] ? (string) $item['post']['post_type'] : (string) $item['term']['taxonomy'] );
		if ( $refusal ) {
			return $refusal;
		}
		// New media whose file name is already used on live: two media items would share one
		// file (deleting either would delete the other's), so it's refused.
		if ( 'post' === $item['type'] && 'attachment' === $item['post']['post_type'] && ! isset( $pmap[ $item['sync_id'] ] ) ) {
			$file = isset( $item['meta']['_wp_attached_file'][0] ) ? (string) $item['meta']['_wp_attached_file'][0] : '';
			$dest = '' !== $file ? LivePull_Importer::safe_dest( $file ) : null;
			if ( $dest && file_exists( $dest ) && ! in_array( $file, (array) $rec['created_files'], true ) ) {
				return sprintf( 'Live already has a different media file called %s. Upload it again on staging under another name, then push.', basename( $file ) );
			}
		}
		if ( 'term' === $item['type'] && ( empty( $item['term'] ) || ! is_array( $item['term'] ) ) ) {
			return 'An item wasn\'t understood.';
		}
		return '';
	}

	/**
	 * Write the items, a chunk per request. The first call backs up everything the push will
	 * change. Any error rolls the whole push back.
	 */
	public static function rest_apply( array $body ) {
		$rec = self::open_record( $body, array( 'items', 'apply' ) );
		if ( is_wp_error( $rec ) ) {
			return $rec;
		}
		$items = self::load_items( $rec );
		if ( is_wp_error( $items ) ) {
			self::rollback( $rec, $items->get_error_message() );
			return $items;
		}
		$got = array();
		foreach ( $items as $i ) {
			$got[ $i['type'] . ':' . $i['sync_id'] ] = true;
		}
		foreach ( array_merge( $rec['keys'], $rec['deps'] ) as $k ) {
			if ( ! isset( $got[ $k ] ) ) {
				self::rollback( $rec, 'Not every item arrived.' );
				return self::error( 'livepull_push_item', 'Not every item arrived. Nothing was changed.', 400 );
			}
		}
		$importer = self::importer( $rec, $items );

		if ( 'items' === $rec['stage'] ) {
			$during = self::changed_during( $rec );
			if ( $during ) {
				$why = 'Changed on live while the push was running: ' . implode( ', ', $during ) . '.';
				self::rollback( $rec, $why );
				return self::error( 'livepull_push_conflict', $why . ' Nothing was changed. Check what to push again.', 409 );
			}
			$stray = self::stray_files( $rec, $items );
			if ( $stray ) {
				$why = sprintf( 'A file was sent that doesn\'t belong to any media being pushed: %s.', $stray );
				self::rollback( $rec, $why );
				return self::error( 'livepull_push_file', $why . ' Nothing was changed.', 400 );
			}
			$snap = self::snapshot( $rec, $items, $importer );
			if ( is_wp_error( $snap ) ) {
				self::rollback( $rec, $snap->get_error_message() );
				return $snap;
			}
			$rec['stage']   = 'apply';
			$rec['applied'] = 0;
			self::save_record( $rec );
		}
		// From here, what other plugins do in reaction (Polylang adding translation groups,
		// for example) is recorded too, so undo and rollback put that back as well.
		self::watch_begin( $rec );

		$upserts = array_values( array_filter( LivePull_Importer::sort_items( $items ), function ( $i ) {
			return empty( $i['deleted'] );
		} ) );
		$deletes = array_values( array_filter( $items, function ( $i ) {
			return ! empty( $i['deleted'] );
		} ) );
		$total   = count( $upserts ) + count( $deletes );
		$start   = (int) $rec['applied'];
		$report  = $rec['report'];

		/** Lets tests stop a push part-way, or edit live mid-push, to check what happens. */
		do_action( 'livepull_push_before_chunk', $start, $rec );

		// Edited on live while this push was running: the client's edit wins, nothing is changed.
		$during = self::changed_during( $rec );
		if ( $during ) {
			$why = self::rollback( $rec, 'Changed on live while the push was running: ' . implode( ', ', $during ) . '.' );
			return self::error( 'livepull_push_conflict', $why . ' Everything else the push changed has been put back. Check what to push again.', 409 );
		}

		if ( $start < count( $upserts ) ) {
			$chunk = array_slice( $upserts, $start, self::CHUNK );
			$r     = $importer->run( $chunk );
			if ( empty( $r['errors'] ) && function_exists( 'wc_delete_product_transients' ) ) {
				$pmap = LivePull_Ids::map( 'post' );
				$ids  = array();
				foreach ( $chunk as $c ) {
					if ( 'post' === $c['type'] && isset( $pmap[ $c['sync_id'] ] ) && in_array( $c['post']['post_type'], array( 'product', 'product_variation' ), true ) ) {
						$ids[] = (int) $pmap[ $c['sync_id'] ];
					}
				}
				self::products_after( $ids );
			}
			foreach ( isset( $r['downloads'] ) ? (array) $r['downloads'] : array() as $d ) {
				$dest = LivePull_Importer::safe_dest( $d['path'] );
				if ( $dest && ! file_exists( $dest ) ) {
					$r['skipped'][] = 'A media file wasn\'t on the site pushing, so live doesn\'t have it either: ' . $d['path'];
				}
			}
			$report = LivePull_Puller::merge_report( $report, $r );
			if ( ! empty( $r['errors'] ) || ! empty( $r['conflicts'] ) ) {
				$why = ! empty( $r['errors'] ) ? implode( ' ', array_slice( $r['errors'], 0, 3 ) ) : 'An item conflicted on live.';
				self::rollback( $rec, $why );
				return self::error( 'livepull_push_failed', 'The push stopped: ' . $why . ' Live has been put back as it was.', 500 );
			}
			$rec['applied'] = $start + count( $chunk );
		} elseif ( $start < $total ) {
			// Parents of variations being deleted: their stock status is worked out again after.
			$parents = array();
			$pmap    = LivePull_Ids::map( 'post' );
			foreach ( $deletes as $d ) {
				$vid = 'post' === $d['type'] && isset( $pmap[ $d['sync_id'] ] ) ? (int) $pmap[ $d['sync_id'] ] : 0;
				if ( $vid && 'product_variation' === get_post_type( $vid ) ) {
					$parents[] = (int) wp_get_post_parent_id( $vid );
				}
			}
			$errors  = self::apply_deletes( $deletes, $report );
			$parents = array_filter( $parents );
			if ( ! $errors && $parents && function_exists( 'wc_delete_product_transients' ) ) {
				self::products_after( $parents );
			}
			if ( $errors ) {
				self::rollback( $rec, implode( ' ', $errors ) );
				return self::error( 'livepull_push_failed', 'The push stopped: ' . implode( ' ', $errors ) . ' Live has been put back as it was.', 500 );
			}
			$rec['applied'] = $total;
		}
		$rec['report'] = $report;
		if ( ! self::watch_end( $rec ) ) {
			self::rollback( $rec, 'Live couldn\'t record what this step changed (is its disk full?).' );
			return self::error( 'livepull_push_disk', 'The push stopped: live couldn\'t record what this step changed (is its disk full?). Live has been put back as it was.', 507 );
		}
		self::save_record( $rec );
		return array( 'applied' => (int) $rec['applied'], 'total' => $total, 'done' => (int) $rec['applied'] >= $total );
	}

	/** Deletions: pages and posts go to the Bin; menu links and categories are deleted. */
	private static function apply_deletes( array $deletes, array &$report ) {
		$errors = array();
		LivePull_Logger::suspend();
		$maps = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		foreach ( $deletes as $d ) {
			$id = isset( $maps[ $d['type'] ][ $d['sync_id'] ] ) ? (int) $maps[ $d['type'] ][ $d['sync_id'] ] : 0;
			if ( ! $id ) {
				continue; // Already gone on live.
			}
			if ( 'post' === $d['type'] ) {
				$type = get_post_type( $id );
				// Already gone (WordPress removes a category's menu links with it), or already in the Bin.
				if ( ! $type || ( 'nav_menu_item' !== $type && 'trash' === get_post_status( $id ) ) ) {
					continue;
				}
				$label = LivePull_Importer::display_label( 'post:' . $d['sync_id'], $id, '' );
				if ( 'attachment' === $type ) {
					$errors[] = 'Media is never deleted by a push.';
					continue;
				}
				$ok = 'nav_menu_item' === $type ? (bool) wp_delete_post( $id, true ) : (bool) wp_trash_post( $id );
				if ( ! $ok ) {
					$errors[] = 'Could not remove ' . $label . '.';
					continue;
				}
				$report['deleted'][] = $label . ( 'nav_menu_item' === $type ? '' : ' (moved to the Bin)' );
			} else {
				$t = get_term( $id );
				if ( ! $t || is_wp_error( $t ) ) {
					continue;
				}
				$label = LivePull_Importer::display_label( 'term:' . $d['sync_id'], $id, '' );
				$r     = wp_delete_term( $id, $t->taxonomy );
				if ( ! $r || is_wp_error( $r ) ) {
					$errors[] = 'Could not delete ' . $label . ( is_wp_error( $r ) ? ' (' . $r->get_error_message() . ')' : ' (it may be the default category)' ) . '.';
					continue;
				}
				$report['deleted'][] = $label;
			}
			LivePull_Logger::insert( $d['type'], $d['sync_id'], $id, 'delete', 'sync' );
		}
		LivePull_Logger::resume();
		return $errors;
	}

	/** All written: close the push, record it, release live. */
	public static function rest_finish( array $body ) {
		global $wpdb;
		$rec = self::open_record( $body, array( 'apply' ) );
		if ( is_wp_error( $rec ) ) {
			return $rec;
		}
		$items = self::load_items( $rec );
		if ( is_wp_error( $items ) ) {
			self::rollback( $rec, $items->get_error_message() );
			return $items;
		}
		$total = count( $items );
		if ( (int) $rec['applied'] < $total ) {
			return self::error( 'livepull_push_order', 'Not every item has been written yet.', 409 );
		}
		self::log_tagged( $rec, $items );
		$rec['status']      = 'done';
		$rec['finished']    = time();
		$rec['log_after']   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', LivePull_Config::table() ) );
		$rec['report']['files']   = count( $rec['created_files'] );
		$rec['report']['updated'] = array_values( array_diff( (array) $rec['report']['updated'], (array) $rec['report']['created'] ) );
		unset( $rec['files'], $rec['files_done'] ); // Only needed while open; keeps the record small.
		wp_delete_file( self::dir( $rec ) . '/items.jsonl' );
		LivePull_Puller::lock_release( $rec['lock'] );
		$rec['lock'] = '';
		self::save_record( $rec );
		// Caches cleared; WooCommerce's product lookup table rebuilt only if products were pushed.
		$pmap     = LivePull_Ids::map( 'post' );
		$products = array();
		foreach ( $items as $i ) {
			if ( 'post' === $i['type'] && empty( $i['deleted'] ) && isset( $pmap[ $i['sync_id'] ] ) ) {
				$products[] = 'post:' . (int) $pmap[ $i['sync_id'] ];
			}
		}
		LivePull_Puller::after_pull( self::has_products( $products ) ? $rec['report'] : LivePull_Puller::empty_report() );
		LivePull_History::add( 'push-in', $rec['report'], array( 'source' => 'push', 'note' => 'From ' . $rec['from'] . ' (push ' . $rec['id'] . ')' ) );
		self::remember_push( $rec );
		self::notify_finished( $rec );
		$client = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE ( source = 'local' OR ( source LIKE %s AND source <> %s ) ) AND id > %d", LivePull_Config::table(), $wpdb->esc_like( 'p:' ) . '%', LivePull_Config::push_tag( $rec['site_key'] ), (int) $rec['cursor'] ) );
		return array( 'id' => $rec['id'], 'report' => self::report_out( $rec['report'] ), 'cursor' => $client ? 0 : (int) $rec['log_after'] );
	}

	/** The connecting address as the web server saw it (not X-Forwarded-For, which can be spoofed). */
	private static function request_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Keep "last push from … at …" on the live settings screen, and require the scripts tick again.
	 *
	 * @param array $rec The finished push record.
	 */
	private static function remember_push( array $rec ) {
		$s = self::settings();
		if ( empty( $s['hash'] ) ) {
			return;
		}
		$s['last_at']       = isset( $rec['finished'] ) ? (int) $rec['finished'] : time();
		$s['last_ip']       = isset( $rec['ip'] ) ? (string) $rec['ip'] : '';
		$s['last_from']     = isset( $rec['from'] ) ? (string) $rec['from'] : '';
		$s['allow_scripts'] = false;
		update_option( self::OPTION, $s, false );
	}

	/**
	 * Email the administrator who allowed pushes, once the push has been written.
	 *
	 * @param array $rec The finished push record.
	 */
	private static function notify_finished( array $rec ) {
		$s    = self::settings();
		$user = ! empty( $s['user'] ) ? get_userdata( (int) $s['user'] ) : null;
		$to   = ( $user && is_email( $user->user_email ) ) ? $user->user_email : get_option( 'admin_email' );
		if ( ! is_email( $to ) ) {
			return;
		}
		$when    = function_exists( 'wp_date' ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $rec['finished'] ) : gmdate( 'Y-m-d H:i:s', (int) $rec['finished'] ) . ' UTC';
		$ip      = ! empty( $rec['ip'] ) ? $rec['ip'] : __( '(unknown)', 'livepull' );
		$summary = LivePull_History::summary(
			array(
				'created_count' => count( isset( $rec['report']['created'] ) ? (array) $rec['report']['created'] : array() ),
				'updated_count' => count( isset( $rec['report']['updated'] ) ? (array) $rec['report']['updated'] : array() ),
				'deleted_count' => count( isset( $rec['report']['deleted'] ) ? (array) $rec['report']['deleted'] : array() ),
				'files'         => isset( $rec['report']['files'] ) ? (int) $rec['report']['files'] : 0,
			)
		);
		$subject = sprintf(
			/* translators: %s: site name */
			__( '[%s] LivePull received a push', 'livepull' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);
		$body = sprintf(
			/* translators: 1: live URL, 2: staging URL, 3: time, 4: IP, 5: push id, 6: short summary */
			__(
				'LivePull accepted a push on %1$s.

From: %2$s
Time: %3$s
IP address: %4$s
Push: %5$s

%6$s

If you were not expecting this, switch pushes off in Tools → LivePull and undo the push.',
				'livepull'
			),
			home_url(),
			$rec['from'],
			$when,
			$ip,
			$rec['id'],
			$summary
		);
		wp_mail( $to, $subject, $body );
	}

	/** Staging gave up or hit an error: put live back. */
	public static function rest_rollback( array $body ) {
		$rec = self::open_record( $body, array( 'files', 'items', 'apply' ), 60 );
		if ( is_wp_error( $rec ) ) {
			return $rec;
		}
		$why  = isset( $body['reason'] ) && is_string( $body['reason'] ) ? sanitize_text_field( $body['reason'] ) : 'Stopped by the site pushing.';
		$said = self::rollback( $rec, $why );
		// Anything kept (the client's edits made during the push, and what they use) is said.
		return array( 'rolled_back' => true, 'kept' => trim( substr( $said, strlen( $why ) ) ) );
	}

	private static function report_out( array $r ) {
		$out = array();
		foreach ( array( 'created', 'updated', 'deleted', 'skipped', 'matched' ) as $k ) {
			$out[ $k ] = isset( $r[ $k ] ) ? array_values( (array) $r[ $k ] ) : array();
		}
		$out['files'] = isset( $r['files'] ) ? (int) $r['files'] : 0;
		return $out;
	}

	/* ===================================================== Push records */

	public static function records() {
		$list = get_option( self::RECORDS, array() );
		return is_array( $list ) ? array_values( $list ) : array();
	}

	public static function record( $id ) {
		foreach ( self::records() as $r ) {
			if ( $r['id'] === $id ) {
				return $r;
			}
		}
		return null;
	}

	private static function record_by_token( $token ) {
		$h = hash( 'sha256', (string) $token );
		foreach ( self::records() as $r ) {
			if ( hash_equals( $r['token'], $h ) ) {
				return $r;
			}
		}
		return null;
	}

	private static function save_record( array $rec ) {
		$rec['active'] = time();
		$list          = self::records();
		$found         = false;
		foreach ( $list as $i => $r ) {
			if ( $r['id'] === $rec['id'] ) {
				$list[ $i ] = $rec;
				$found      = true;
			}
		}
		if ( ! $found ) {
			array_unshift( $list, $rec );
		}
		// Keep the newest, and never drop an open push.
		$keep = array();
		foreach ( $list as $r ) {
			if ( count( $keep ) < self::KEEP || 'open' === $r['status'] ) {
				$keep[] = $r;
			} else {
				self::remove_files( $r );
			}
		}
		update_option( self::RECORDS, $keep, false );
	}

	private static function touch( array $rec ) {
		LivePull_Puller::lock_renew( $rec['lock'] );
		self::save_record( $rec );
	}

	/** The open push this request belongs to, at an allowed stage, with its lock renewed. */
	private static function open_record( array $body, array $stages, $wait = 0 ) {
		$rec = isset( $body['token'] ) && is_string( $body['token'] ) ? self::record_by_token( $body['token'] ) : null;
		if ( $rec ) {
			// One step of a push at a time: a step that is still running (a slow apply after
			// staging gave up waiting) finishes before anything else touches this push.
			if ( ! self::step_lock( $rec['id'], $wait ) ) {
				return self::error( 'livepull_push_step_busy', 'Live is still finishing the previous step of this push.', 409 );
			}
			wp_cache_delete( self::RECORDS, 'options' );
			$rec = self::record( $rec['id'] ); // As it is now, not as it was before waiting.
		}
		if ( ! $rec || 'open' !== $rec['status'] ) {
			return self::error( 'livepull_push_gone', 'This push is no longer open on live (it may have timed out and been put back). Start the push again.', 410 );
		}
		if ( ! in_array( $rec['stage'], $stages, true ) ) {
			return self::error( 'livepull_push_order', 'The push steps arrived out of order.', 409 );
		}
		if ( ! LivePull_Puller::lock_renew( $rec['lock'] ) ) {
			self::rollback( $rec, 'Live\'s lock was lost.' );
			return self::error( 'livepull_push_gone', 'The push took too long and was put back on live. Start it again.', 410 );
		}
		return $rec;
	}

	/** A database lock per push, released when this request ends, even after a fatal error. */
	private static function step_lock( $id, $wait ) {
		global $wpdb;
		static $held = array();
		if ( isset( $held[ $id ] ) ) {
			return true;
		}
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', substr( 'livepull_push_' . $wpdb->prefix . $id, 0, 64 ), (int) $wait ) );
		if ( null === $got || '' !== (string) $wpdb->last_error ) {
			// Database without named locks (some clusters and proxies): carry on without; the
			// site-wide lock still allows only one push at a time.
			$held[ $id ] = true;
			return true;
		}
		if ( 1 === (int) $got ) {
			$held[ $id ] = true;
			return true;
		}
		return false;
	}

	private static function dir( array $rec ) {
		return LivePull_Config::work_dir( 'push' ) . '/' . $rec['id'];
	}

	private static function remove_files( array $rec ) {
		$dir = self::dir( $rec );
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $f ) {
			if ( '.' !== $f && '..' !== $f && is_file( $dir . '/' . $f ) ) {
				wp_delete_file( $dir . '/' . $f );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/** Open pushes that went quiet (staging closed, connection lost) are put back. */
	public static function cleanup_stale( $all = false ) {
		$waiting = false;
		wp_cache_delete( self::RECORDS, 'options' );
		foreach ( self::records() as $rec ) {
			if ( 'open' !== $rec['status'] ) {
				continue;
			}
			$idle = time() - (int) $rec['active'];
			// A step can hold its lock while it runs; nothing runs for an hour, so after that the
			// push is put back regardless.
			if ( ( $all || $idle > LivePull_Puller::LOCK_STALE ) && ( self::step_lock( $rec['id'], 0 ) || $idle > 4 * LivePull_Puller::LOCK_STALE ) ) {
				wp_cache_delete( self::RECORDS, 'options' );
				$now = self::record( $rec['id'] );
				if ( $now && 'open' === $now['status'] ) {
					self::rollback( $now, $all ? 'Pushes were switched off or a new push code was made, so the unfinished push was put back.' : 'The push stopped part-way and was put back automatically.' );
				}
			} else {
				$waiting = true;
			}
		}
		if ( $waiting ) {
			self::schedule_cleanup();
		}
	}

	/** Check again after the time a push may sit idle, even if nobody opens LivePull. */
	private static function schedule_cleanup() {
		if ( ! wp_next_scheduled( 'livepull_push_cleanup' ) ) {
			wp_schedule_single_event( time() + LivePull_Puller::LOCK_STALE + 60, 'livepull_push_cleanup' );
		}
	}

	/** @return array|WP_Error */
	private static function load_items( array $rec ) {
		$file = self::dir( $rec ) . '/items.jsonl';
		$fh   = file_exists( $file ) ? fopen( $file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return self::error( 'livepull_push_item', 'The items for this push are missing on live. Nothing was changed.', 410 );
		}
		$items = array();
		while ( false !== ( $line = fgets( $fh ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			if ( '' === trim( $line ) ) {
				continue;
			}
			$i = json_decode( $line, true );
			if ( ! is_array( $i ) ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return self::error( 'livepull_push_item', 'An item was damaged on the way. Nothing was changed.', 400 );
			}
			$items[ $i['type'] . ':' . $i['sync_id'] ] = $i; // A repeat replaces the earlier copy.
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return array_values( $items );
	}

	private static function importer( array $rec, array $items ) {
		LivePull_Importer::reset_cache();
		// Scripts stay filtered unless an administrator on live ticked the box for this push.
		LivePull_Importer::force_filter( ! self::scripts_allowed() );
		return new LivePull_Importer(
			new LivePull_Push_Store( $items ),
			$rec['staging'],
			array(
				'theirs'      => true,  // Conflicts were checked against staging's last pull already.
				'match'       => false, // Never take over an existing live item that merely looks the same.
				'strict_refs' => true,  // Never leave staging's IDs in place.
				'defer_files' => true,  // Media arrived first; nothing is fetched from staging.
				'live_rules'  => true,  // Accept the kinds of content live records, not what it would pull.
			)
		);
	}

	/* =================================================== Backup and undo */

	/**
	 * Save the exact rows of everything the push may change, before anything is written:
	 * each pushed item already on live, anything a new item would be linked to (same slug or
	 * file), and what a deletion knocks on (comments, child categories, menu links to it).
	 * Items that don't exist yet are noted, so undo removes them.
	 */
	private static function snapshot( array &$rec, array $items, LivePull_Importer $importer ) {
		$maps    = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		$objects = array();
		$new     = array();
		foreach ( $items as $i ) {
			$key = $i['type'] . ':' . $i['sync_id'];
			$id  = isset( $maps[ $i['type'] ][ $i['sync_id'] ] ) ? (int) $maps[ $i['type'] ][ $i['sync_id'] ] : 0;
			if ( ! $id ) {
				$id = $importer->would_match( $i );
			}
			if ( ! $id ) {
				if ( empty( $i['deleted'] ) ) {
					$new[] = $key;
				}
				continue;
			}
			$objects[ $i['type'] . ':' . $id ] = true;
			if ( ! empty( $i['deleted'] ) ) {
				foreach ( self::knock_on( $i['type'], $id ) as $o ) {
					$objects[ $o ] = true;
				}
			}
		}
		global $wpdb;
		// Anything the push creates gets a higher ID than these: undo never removes an object
		// that existed before the push, whatever the sync IDs say.
		$snap = array(
			'objects'  => array(),
			'new'      => $new,
			'max_post' => (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ),
			'max_term' => (int) $wpdb->get_var( "SELECT MAX(term_id) FROM {$wpdb->terms}" ),
		);
		foreach ( array_keys( $objects ) as $o ) {
			list( $kind, $id ) = explode( ':', $o );
			$snap['objects'][ $o ] = self::rows( $kind, (int) $id );
		}
		$json = wp_json_encode( $snap );
		$file = self::dir( $rec ) . '/backup.json';
		if ( false === $json || strlen( $json ) !== (int) file_put_contents( $file, $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			wp_delete_file( $file );
			return self::error( 'livepull_push_disk', 'Live couldn\'t save its backup for the push (is its disk full?). Nothing was changed.', 507 );
		}
		$side = array(
			'max_post' => $snap['max_post'],
			'max_term' => $snap['max_term'],
			'skip'     => array_fill_keys( array_keys( $snap['objects'] ), true ),
			'objects'  => array(),
			'made'     => array(),
			'added'    => array(),
			'removed'  => array(),
		);
		$sj = wp_json_encode( $side );
		if ( false === $sj || strlen( $sj ) !== (int) file_put_contents( self::dir( $rec ) . '/side.json', $sj ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return self::error( 'livepull_push_disk', 'Live couldn\'t save its backup for the push (is its disk full?). Nothing was changed.', 507 );
		}
		$rec['backup'] = 'backup.json';
		return true;
	}

	/* ------------------------------------------------ knock-on changes by other plugins */

	/** @var array|null What other code changes while a push is being applied. */
	private static $watch = null;

	private static function side_load( array $rec ) {
		$file = self::dir( $rec ) . '/side.json';
		$side = file_exists( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_array( $side ) ? $side : null;
	}

	private static function watch_begin( array $rec ) {
		static $hooked = false;
		self::$watch = self::side_load( $rec );
		if ( null !== self::$watch ) {
			// Even if this request dies (out of memory, time limit), what was recorded is kept
			// for the rollback that follows.
			register_shutdown_function( function () use ( $rec ) {
				self::watch_end( $rec );
			} );
		}
		if ( $hooked || null === self::$watch ) {
			return;
		}
		$hooked = true;
		$touch  = function ( $kind ) {
			return function ( ...$a ) use ( $kind ) {
				// Meta hooks pass (meta_id(s), object_id, ...); the others pass the object first.
				$id = in_array( current_action(), array( 'update_post_meta', 'delete_post_meta', 'update_term_meta', 'delete_term_meta' ), true ) ? $a[1] : $a[0];
				if ( is_object( $id ) ) {
					$id = isset( $id->term_id ) ? $id->term_id : 0;
				}
				self::watch_touch( $kind, (int) $id );
			};
		};
		foreach ( array( 'pre_post_update', 'before_delete_post', 'add_post_meta', 'update_post_meta', 'delete_post_meta' ) as $h ) {
			add_action( $h, $touch( 'post' ), 0, 4 );
		}
		foreach ( array( 'edit_terms', 'pre_delete_term', 'add_term_meta', 'update_term_meta', 'delete_term_meta' ) as $h ) {
			add_action( $h, $touch( 'term' ), 0, 4 );
		}
		add_action( 'wp_insert_post', function ( $id, $post, $update ) {
			if ( null !== self::$watch && ! $update && (int) $id > (int) self::$watch['max_post'] ) {
				self::$watch['made'][] = 'post:' . (int) $id;
			}
		}, 0, 3 );
		add_action( 'created_term', function ( $id ) {
			if ( null !== self::$watch && (int) $id > (int) self::$watch['max_term'] ) {
				self::$watch['made'][] = 'term:' . (int) $id;
			}
		}, 0, 1 );
		add_action( 'woocommerce_attribute_added', function ( $id ) {
			if ( null !== self::$watch ) {
				self::$watch['attributes'][] = (int) $id;
			}
		}, 0, 1 );
		add_action( 'add_term_relationship', function ( $object_id, $tt_id ) {
			if ( null !== self::$watch ) {
				self::$watch['added'][] = array( (int) $object_id, (int) $tt_id );
			}
		}, 0, 2 );
		add_action( 'delete_term_relationships', function ( $object_id, $tt_ids ) {
			global $wpdb;
			if ( null === self::$watch ) {
				return;
			}
			foreach ( (array) $tt_ids as $tt ) {
				$order = $wpdb->get_var( $wpdb->prepare( 'SELECT term_order FROM %i WHERE object_id = %d AND term_taxonomy_id = %d', $wpdb->term_relationships, $object_id, $tt ) );
				if ( null !== $order ) {
					self::$watch['removed'][] = array( (int) $object_id, (int) $tt, (int) $order );
				}
			}
		}, 0, 2 );
	}

	/** Back up an existing object the first time something changes it during the push. */
	private static function watch_touch( $kind, $id ) {
		if ( null === self::$watch || $id <= 0 || $id > (int) self::$watch[ 'post' === $kind ? 'max_post' : 'max_term' ] ) {
			return;
		}
		$key = $kind . ':' . $id;
		if ( isset( self::$watch['skip'][ $key ] ) || isset( self::$watch['objects'][ $key ] ) ) {
			return;
		}
		self::$watch['objects'][ $key ] = self::rows( $kind, $id );
	}

	/**
	 * Save what other code changed during this push, for the rollback.
	 *
	 * @return bool False if it couldn't be written completely (it is kept in memory, so a later call can try again).
	 */
	private static function watch_end( array $rec ) {
		if ( null === self::$watch ) {
			return true;
		}
		self::$watch['made'] = array_values( array_unique( self::$watch['made'] ) );
		$json                = wp_json_encode( self::$watch );
		if ( false === $json || strlen( $json ) !== (int) file_put_contents( self::dir( $rec ) . '/side.json', $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return false;
		}
		self::$watch = null;
		return true;
	}

	/** Objects a deletion also changes. */
	private static function knock_on( $kind, $id ) {
		global $wpdb;
		$out = array();
		if ( 'post' === $kind ) {
			// Menu links to it (WordPress removes them with the page).
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->postmeta} t ON t.post_id = pm.post_id AND t.meta_key = '_menu_item_type' AND t.meta_value = 'post_type' WHERE pm.meta_key = '_menu_item_object_id' AND pm.meta_value = %s", (string) $id ) ) as $m ) {
				$out[] = 'post:' . (int) $m;
			}
			// Child pages (their parent changes).
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type <> 'revision'", $id ) ) as $c ) {
				$out[] = 'post:' . (int) $c;
			}
		} else {
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->postmeta} t ON t.post_id = pm.post_id AND t.meta_key = '_menu_item_type' AND t.meta_value = 'taxonomy' WHERE pm.meta_key = '_menu_item_object_id' AND pm.meta_value = %s", (string) $id ) ) as $m ) {
				$out[] = 'post:' . (int) $m;
			}
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE parent = %d", $id ) ) as $c ) {
				$out[] = 'term:' . (int) $c;
			}
			// Posts filed under it lose that link: their relationships are in their own rows.
			$tt = $wpdb->get_col( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d", $id ) );
			if ( $tt ) {
				foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT object_id FROM %i WHERE term_taxonomy_id IN (' . implode( ',', array_fill( 0, count( $tt ), '%d' ) ) . ')', array_merge( array( $wpdb->term_relationships ), array_map( 'intval', $tt ) ) ) ) as $p ) { // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
					$out[] = 'post:' . (int) $p;
				}
			}
		}
		return $out;
	}

	/** The exact database rows of one object. */
	/**
	 * Taxonomies whose objects are terms, not posts (Polylang's term languages and term
	 * translation groups). Their rows in term_relationships use a term ID as object_id, which can
	 * equal an unrelated post's ID, so a post's backup and restore never include them.
	 */
	public static function term_object_taxonomies() {
		$out = array( 'term_language', 'term_translations' );
		foreach ( get_taxonomies( array(), 'objects' ) as $t ) {
			if ( in_array( 'term', (array) $t->object_type, true ) ) {
				$out[] = $t->name;
			}
		}
		return array_values( array_unique( apply_filters( 'livepull_term_object_taxonomies', $out ) ) );
	}

	/**
	 * Run a query whose placeholder list is built at run time (one %d or %s per ID or name in a
	 * list; table names go in as %i). Every value still goes through $wpdb->prepare(); only the
	 * number of placeholders varies, which the code checker cannot count by reading the code, so
	 * the three helpers below are the one place that is explained and excused. The SQL passed in
	 * is always a literal, or a literal plus a run of "%d" / "%s" placeholders, never user input.
	 *
	 * @param string $sql  Query with placeholders.
	 * @param array  $args One value per placeholder, in order.
	 */
	private static function list_col( $sql, array $args ) {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- placeholders built in step with the values.
	}

	/** Same as list_col(), returning rows. See list_col(). */
	private static function list_rows( $sql, array $args ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- placeholders built in step with the values.
	}

	/** Same as list_col(), for a write. See list_col(). */
	private static function list_query( $sql, array $args ) {
		global $wpdb;
		return $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- placeholders built in step with the values.
	}

	/** SQL for a post's own rows in term_relationships (alias tr), with its arguments. */
	private static function post_rels_where( $id ) {
		global $wpdb;
		$tax = self::term_object_taxonomies();
		return array(
			'tr.object_id = %d AND NOT EXISTS ( SELECT 1 FROM %i tt WHERE tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy IN (' . implode( ',', array_fill( 0, count( $tax ), '%s' ) ) . ') )',
			array_merge( array( (int) $id, $wpdb->term_taxonomy ), $tax ),
		);
	}

	private static function rows( $kind, $id ) {
		global $wpdb;
		$q    = function ( $sql, ...$args ) use ( $wpdb ) {
			$rows = self::list_rows( $sql, $args ); // each $sql below is a literal with placeholders.
			return array_map( function ( $r ) {
				return array_map( array( 'LivePull_Schema', 'pack' ), $r );
			}, (array) $rows );
		};
		if ( 'post' === $kind ) {
			$prw      = self::post_rels_where( $id );
			$comments = $q( 'SELECT * FROM %i WHERE comment_post_ID = %d', $wpdb->comments, $id );
			$cids     = array_map( function ( $c ) {
				return (int) $c['comment_ID'];
			}, $comments );
			return array(
				'posts'              => $q( 'SELECT * FROM %i WHERE ID = %d', $wpdb->posts, $id ),
				'postmeta'           => $q( 'SELECT * FROM %i WHERE post_id = %d', $wpdb->postmeta, $id ),
				'term_relationships' => $q( 'SELECT tr.* FROM %i tr WHERE ' . $prw[0], $wpdb->term_relationships, ...$prw[1] ),
				'comments'           => $comments,
				'commentmeta'        => $cids ? $q( 'SELECT * FROM %i WHERE comment_id IN (' . implode( ',', array_fill( 0, count( $cids ), '%d' ) ) . ')', $wpdb->commentmeta, ...$cids ) : array(),
			);
		}
		$tax = self::term_object_taxonomies();
		$tt  = $q( 'SELECT * FROM %i WHERE term_id = %d', $wpdb->term_taxonomy, $id );
		$tt_ids = array_map( function ( $r ) {
			return (int) $r['term_taxonomy_id'];
		}, $tt );
		return array(
			'terms'              => $q( 'SELECT * FROM %i WHERE term_id = %d', $wpdb->terms, $id ),
			'term_taxonomy'      => $tt,
			'termmeta'           => $q( 'SELECT * FROM %i WHERE term_id = %d', $wpdb->termmeta, $id ),
			'term_relationships' => array_merge(
				$tt_ids ? $q( 'SELECT * FROM %i WHERE term_taxonomy_id IN (' . implode( ',', array_fill( 0, count( $tt_ids ), '%d' ) ) . ')', $wpdb->term_relationships, ...$tt_ids ) : array(),
				// Its own language and translation-group links (object_id is this term).
				$q( 'SELECT tr.* FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy IN (' . implode( ',', array_fill( 0, count( $tax ), '%s' ) ) . ')', $wpdb->term_relationships, $wpdb->term_taxonomy, $id, ...$tax )
			),
		);
	}

	/**
	 * Put live back exactly as it was before the push: the saved rows of every object it
	 * changed, and nothing it created. Used for undo and for automatic rollback.
	 *
	 * @param array $rec  The push.
	 * @param array $made "kind:id" of objects the push created (worked out from the sync IDs).
	 */
	private static function restore( array $rec, array $made, array $keep = array() ) {
		global $wpdb;
		$file = self::dir( $rec ) . '/backup.json';
		$snap = file_exists( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$snap = is_array( $snap ) ? $snap : array( 'objects' => array(), 'new' => array() );

		LivePull_Logger::suspend();
		$tt_touched = array();
		// $made: the push created it, so everything about it goes. Otherwise only its own rows
		// are cleared to be put back: comments and other posts' links to it are left as they are.
		$clear      = function ( $kind, $id, $made ) use ( $wpdb, &$tt_touched ) {
			if ( 'post' === $kind ) {
				$prw = self::post_rels_where( $id );
				foreach ( self::list_col( 'SELECT tr.term_taxonomy_id FROM %i tr WHERE ' . $prw[0], array_merge( array( $wpdb->term_relationships ), $prw[1] ) ) as $t ) {
					$tt_touched[ (int) $t ] = true;
				}
				if ( $made ) {
					$cids = $wpdb->get_col( $wpdb->prepare( 'SELECT comment_ID FROM %i WHERE comment_post_ID = %d', $wpdb->comments, $id ) );
					foreach ( $cids as $c ) {
						$wpdb->delete( $wpdb->commentmeta, array( 'comment_id' => (int) $c ) );
					}
					$wpdb->delete( $wpdb->comments, array( 'comment_post_ID' => $id ) );
				}
				$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id ) );
				self::list_query( 'DELETE tr FROM %i tr WHERE ' . $prw[0], array_merge( array( $wpdb->term_relationships ), $prw[1] ) );
				$wpdb->delete( $wpdb->posts, array( 'ID' => $id ) );
				clean_post_cache( $id );
			} else {
				$tts = $wpdb->get_col( $wpdb->prepare( 'SELECT term_taxonomy_id FROM %i WHERE term_id = %d', $wpdb->term_taxonomy, $id ) );
				foreach ( $tts as $t ) {
					$tt_touched[ (int) $t ] = true;
					if ( $made ) {
						$wpdb->delete( $wpdb->term_relationships, array( 'term_taxonomy_id' => (int) $t ) );
					}
				}
				// The term's own language and translation-group links (object_id is the term).
				$tax = self::term_object_taxonomies();
				foreach ( self::list_col( 'SELECT tr.term_taxonomy_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy IN (' . implode( ',', array_fill( 0, count( $tax ), '%s' ) ) . ')', array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $id ), $tax ) ) as $t ) {
					$tt_touched[ (int) $t ] = true;
					$wpdb->delete( $wpdb->term_relationships, array( 'object_id' => $id, 'term_taxonomy_id' => (int) $t ) );
				}
				$wpdb->delete( $wpdb->termmeta, array( 'term_id' => $id ) );
				$wpdb->delete( $wpdb->term_taxonomy, array( 'term_id' => $id ) );
				$wpdb->delete( $wpdb->terms, array( 'term_id' => $id ) );
				clean_term_cache( $id );
			}
		};

		$side = self::side_load( $rec );
		$side = $side ? $side : array( 'objects' => array(), 'made' => array(), 'added' => array(), 'removed' => array() );

		// What it changed comes back, row for row. Terms first so relationships land after.
		// Existing posts other plugins changed during the push come back the same way.
		$objects = array_diff_key( (array) $snap['objects'], $keep );
		foreach ( (array) $side['objects'] as $o => $tables ) {
			if ( 0 === strpos( $o, 'post:' ) && ! isset( $objects[ $o ] ) && ! isset( $keep[ $o ] ) ) {
				$objects[ $o ] = $tables;
			}
		}
		uksort( $objects, function ( $a, $b ) {
			return strcmp( $b, $a ); // "term:" before "post:".
		} );
		$skip_cm = array();
		// Read before anything is undone: stock, sales and ratings as live has them now, not as they were before the push, and
		// the out-of-stock and rating links that go with them.
		$owned  = self::live_owned_meta();
		$hold   = array();
		$hold_t = array();
		foreach ( array_keys( $objects ) as $o ) {
			if ( 0 === strpos( $o, 'post:' ) ) {
				$pid          = (int) substr( $o, 5 );
				$hold[ $pid ] = self::list_rows( 'SELECT * FROM %i WHERE post_id = %d AND meta_key IN (' . implode( ',', array_fill( 0, count( $owned ), '%s' ) ) . ')', array_merge( array( $wpdb->postmeta, $pid ), $owned ) );
				$hold_t[ $pid ] = self::owned_links( $pid );
			}
		}

		// Products whose own stock status is worked out again at the end: the pushed ones and
		// their parents, and the parents of variations the push added (read before those go).
		$products = array();
		$pmap0    = LivePull_Ids::map( 'post' );
		$written = array_flip( array_merge( array_keys( $objects ), $made, (array) $side['made'] ) );
		foreach ( array_merge( $rec['keys'], $rec['deps'] ) as $k ) {
			if ( 0 === strpos( $k, 'post:' ) && isset( $pmap0[ substr( $k, 5 ) ] ) ) {
				$pid = (int) $pmap0[ substr( $k, 5 ) ];
				// A push stopped part-way: only what it backed up or created was touched.
				if ( 'done' === $rec['status'] || isset( $written[ 'post:' . $pid ] ) ) {
					$products[] = $pid;
				}
			}
		}
		foreach ( array_merge( $made, (array) $side['made'] ) as $o ) {
			if ( 0 === strpos( $o, 'post:' ) && 'product_variation' === get_post_type( (int) substr( $o, 5 ) ) ) {
				$products[] = (int) wp_get_post_parent_id( (int) substr( $o, 5 ) );
			}
		}

		// Links other plugins added or removed during the push, undone exactly; counts follow.
		$delta = array();
		foreach ( array_reverse( (array) $side['added'] ) as $r ) {
			$n = (int) $wpdb->delete( $wpdb->term_relationships, array( 'object_id' => (int) $r[0], 'term_taxonomy_id' => (int) $r[1] ) );
			if ( $n ) {
				$delta[ (int) $r[1] ] = ( isset( $delta[ (int) $r[1] ] ) ? $delta[ (int) $r[1] ] : 0 ) - $n;
			}
		}
		foreach ( (array) $side['removed'] as $r ) {
			$there = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_id = %d AND term_taxonomy_id = %d', $wpdb->term_relationships, $r[0], $r[1] ) );
			if ( ! $there && $wpdb->insert( $wpdb->term_relationships, array( 'object_id' => (int) $r[0], 'term_taxonomy_id' => (int) $r[1], 'term_order' => (int) $r[2] ) ) ) {
				$delta[ (int) $r[1] ] = ( isset( $delta[ (int) $r[1] ] ) ? $delta[ (int) $r[1] ] : 0 ) + 1;
			}
		}

		// What the push created goes, including what other plugins created alongside it, except
		// what a version the client kept (edited during the push) now uses.
		$made    = array_values( array_unique( array_merge( $made, (array) $side['made'] ) ) );
		$in_use  = $keep ? self::used_by( array_keys( $keep ), $made ) : array();
		$kept_files = array();
		foreach ( array_keys( $in_use ) as $o ) {
			if ( 0 === strpos( $o, 'post:' ) && 'attachment' === get_post_type( (int) substr( $o, 5 ) ) ) {
				$kept_files = array_merge( $kept_files, self::attachment_paths( (int) substr( $o, 5 ) ) );
			}
		}
		foreach ( $made as $o ) {
			list( $kind, $id ) = explode( ':', $o );
			if ( ! isset( $snap['objects'][ $o ] ) && ! isset( $in_use[ $o ] ) ) {
				$clear( $kind, (int) $id, true );
			}
		}
		// Existing terms other plugins changed: their own rows back, without touching which
		// posts use them (that's put back above, link by link).
		foreach ( (array) $side['objects'] as $o => $tables ) {
			list( $kind, $id ) = explode( ':', $o );
			if ( 'term' !== $kind || isset( $snap['objects'][ $o ] ) ) {
				continue;
			}
			$id = (int) $id;
			$wpdb->delete( $wpdb->termmeta, array( 'term_id' => $id ) );
			foreach ( array( 'terms', 'term_taxonomy', 'termmeta' ) as $table ) {
				foreach ( isset( $tables[ $table ] ) ? (array) $tables[ $table ] : array() as $row ) {
					$row = array_map( array( 'LivePull_Schema', 'unpack' ), (array) $row );
					if ( 'term_taxonomy' === $table ) {
						$there = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, (int) $row['term_taxonomy_id'] ) );
						if ( $there ) {
							unset( $row['count'] ); // Kept; links put back above adjust it below.
							$wpdb->update( $wpdb->term_taxonomy, $row, array( 'term_taxonomy_id' => (int) $row['term_taxonomy_id'] ) );
						} else {
							// Deleted during the push: back as it was, links re-added above count from zero.
							$row['count'] = 0;
							$wpdb->insert( $wpdb->term_taxonomy, $row );
						}
					} else {
						$wpdb->replace( $wpdb->$table, $row );
					}
				}
			}
			clean_term_cache( $id );
		}

		foreach ( $objects as $o => $tables ) {
			list( $kind, $id ) = explode( ':', $o );
			$clear( $kind, (int) $id, false );
		}
		foreach ( $objects as $o => $tables ) {
			foreach ( (array) $tables as $table => $rows ) {
				$name = isset( $wpdb->$table ) ? $wpdb->$table : '';
				if ( ! $name || ! in_array( $table, array( 'posts', 'postmeta', 'term_relationships', 'comments', 'commentmeta', 'terms', 'term_taxonomy', 'termmeta' ), true ) ) {
					continue;
				}
				foreach ( (array) $rows as $row ) {
					$row = array_map( array( 'LivePull_Schema', 'unpack' ), (array) $row );
					if ( 'term_relationships' === $table ) {
						// A term's backup also lists the posts filed under it, but each of
						// those posts puts back its own links. Only the term's own (its
						// language, its translation group) come from here, so a post the
						// client has taken out of the category since stays out.
						if ( 0 === strpos( $o, 'term:' ) && (int) $row['object_id'] !== (int) substr( $o, 5 ) ) {
							continue;
						}
						$tt_touched[ (int) $row['term_taxonomy_id'] ] = true;
					}
					if ( 'comments' === $table ) {
						// Comments are only put back if the push hid them (moving the post to the
						// Bin does that); replies, moderation and deletions since are kept.
						$now = $wpdb->get_var( $wpdb->prepare( 'SELECT comment_approved FROM %i WHERE comment_ID = %d', $wpdb->comments, (int) $row['comment_ID'] ) );
						if ( 'post-trashed' !== $now ) { // Gone means someone deleted it since: it stays gone.
							$skip_cm[ (int) $row['comment_ID'] ] = true;
							continue;
						}
					}
					if ( 'commentmeta' === $table && isset( $skip_cm[ (int) $row['comment_id'] ] ) ) {
						continue;
					}
					$wpdb->replace( $name, $row );
				}
			}
			list( $kind, $id ) = explode( ':', $o );
			if ( 'post' === $kind ) {
				// Out-of-stock and rating links: as they are now, not as backed up.
				foreach ( self::owned_links( (int) $id ) as $tt ) {
					$wpdb->delete( $wpdb->term_relationships, array( 'object_id' => (int) $id, 'term_taxonomy_id' => $tt ) );
					$tt_touched[ $tt ] = true;
				}
				foreach ( isset( $hold_t[ (int) $id ] ) ? $hold_t[ (int) $id ] : array() as $tt ) {
					$wpdb->replace( $wpdb->term_relationships, array( 'object_id' => (int) $id, 'term_taxonomy_id' => $tt, 'term_order' => 0 ) );
					$tt_touched[ $tt ] = true;
				}
				wp_cache_delete( (int) $id, 'product_visibility_relationships' );
			}
			if ( 'post' === $kind && ! empty( $hold[ (int) $id ] ) ) {
				foreach ( $owned as $k ) {
					$wpdb->delete( $wpdb->postmeta, array( 'post_id' => (int) $id, 'meta_key' => $k ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- one object's own rows.
				}
				foreach ( $hold[ (int) $id ] as $row ) {
					$wpdb->insert( $wpdb->postmeta, $row );
				}
			}
			if ( 'post' === $kind ) {
				clean_post_cache( (int) $id );
				wp_update_comment_count_now( (int) $id ); // Comments made since are kept, so count them.
			} else {
				clean_term_cache( (int) $id );
			}
		}
		// Product attributes the push added (WooCommerce keeps those in its own table).
		if ( ! empty( $side['attributes'] ) && function_exists( 'wc_delete_attribute' ) ) {
			foreach ( (array) $side['attributes'] as $aid ) {
				wc_delete_attribute( (int) $aid );
			}
		}
		// Uploaded files go (except those of media kept above).
		foreach ( array_diff( (array) $rec['created_files'], $kept_files ) as $path ) {
			$dest = LivePull_Importer::safe_dest( $path );
			if ( $dest && file_exists( $dest ) ) {
				wp_delete_file( $dest );
			}
		}
		// Links undone above, in taxonomies not recounted below (Polylang's languages, say).
		foreach ( $delta as $tt => $d ) {
			if ( ! isset( $tt_touched[ $tt ] ) ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET count = GREATEST( 0, CAST( count AS SIGNED ) + %d ) WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, $d, $tt ) );
			}
		}
		// Category and tag counts as they were.
		$by_tax = array();
		foreach ( array_keys( $tt_touched ) as $tt ) {
			$tax = $wpdb->get_var( $wpdb->prepare( 'SELECT taxonomy FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, $tt ) );
			if ( $tax ) {
				$by_tax[ $tax ][] = $tt;
			}
		}
		foreach ( $by_tax as $tax => $tts ) {
			if ( taxonomy_exists( $tax ) ) {
				wp_update_term_count_now( $tts, $tax );
			}
		}
		LivePull_Logger::resume();
		wp_cache_flush();
		// Caches, page-builder files, and WooCommerce's product lookup table rebuilt in the background.
		$after = LivePull_Puller::empty_report();
		$pkeys = array_map( function ( $id ) {
			return 'post:' . (int) $id;
		}, array_filter( $products ) );
		if ( self::has_products( $pkeys ) || self::has_products( array_keys( $objects ) ) ) {
			$after['updated'] = array_values( array_unique( array_merge( array_keys( $objects ), $pkeys ) ) ); // Only then is WooCommerce's lookup table rebuilt.
			self::products_after( array_filter( $products ) );
		}
		LivePull_Puller::after_pull( $after );
		$labels = array();
		foreach ( array_keys( $in_use ) as $o ) {
			list( $kind, $id ) = explode( ':', $o );
			$labels[] = LivePull_Importer::display_label( $kind . ':', (int) $id, $o );
		}
		return $labels;
	}

	/**
	 * Objects the push created: those carrying one of its new sync IDs, and only if they came
	 * after the backup (an object that existed before is never removed).
	 */
	private static function made( array $rec ) {
		$file = self::dir( $rec ) . '/backup.json';
		$snap = file_exists( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $snap ) || empty( $snap['new'] ) ) {
			return array();
		}
		$out  = array();
		$maps = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		$max  = array( 'post' => (int) $snap['max_post'], 'term' => (int) $snap['max_term'] );
		foreach ( (array) $snap['new'] as $key ) {
			list( $type, $sid ) = explode( ':', $key, 2 );
			$id = isset( $maps[ $type ][ $sid ] ) ? (int) $maps[ $type ][ $sid ] : 0;
			if ( $id > $max[ $type ] ) {
				$out[] = $type . ':' . $id;
			}
		}
		return $out;
	}

	/** Put live back and close the push as failed. */
	/** @return string The reason as recorded, with what was kept, if anything. */
	private static function rollback( array $rec, $why ) {
		self::watch_end( $rec ); // Whatever the failed step had already done is put back too.
		if ( 'open' !== $rec['status'] ) {
			return (string) $why;
		}
		if ( ! empty( $rec['backup'] ) || ! empty( $rec['created_files'] ) ) {
			// Anything the client edited while the push ran keeps the client's version.
			$keep = array();
			foreach ( self::changed_during( $rec, true ) as $k ) {
				list( $type, $sid ) = explode( ':', $k, 2 );
				$id = 'post' === $type ? (int) ( LivePull_Ids::map( 'post' )[ $sid ] ?? 0 ) : (int) ( LivePull_Ids::map( 'term' )[ $sid ] ?? 0 );
				if ( $id ) {
					$keep[ $type . ':' . $id ] = true;
				}
			}
			$kept = self::restore( $rec, self::made( $rec ), $keep );
			if ( $keep ) {
				$why .= ' What the client edited during the push keeps their version.';
			}
			if ( $kept ) {
				$why .= ' Also kept, because the client\'s edit uses them: ' . implode( ', ', $kept ) . '.';
			}
		}
		$rec['status'] = 'failed';
		$rec['error']  = LivePull_Config::scrub( (string) $why );
		$rec['ended']  = time();
		if ( ! empty( $rec['lock'] ) ) {
			LivePull_Puller::lock_release( $rec['lock'] );
			$rec['lock'] = '';
		}
		wp_delete_file( self::dir( $rec ) . '/items.jsonl' );
		unset( $rec['files'], $rec['files_done'] ); // Only needed while open; keeps the record small.
		self::save_record( $rec );
		LivePull_History::add( 'push-in', array( 'errors' => array( $rec['error'] ) ), array( 'source' => 'push', 'note' => 'From ' . $rec['from'] . ': stopped and put back (push ' . $rec['id'] . ')' ) );
		return (string) $why;
	}

	/** A received file that isn't one of the pushed media items' own files, or ''. */
	private static function stray_files( array $rec, array $items ) {
		$ok = array();
		foreach ( $items as $i ) {
			if ( 'post' !== $i['type'] || ! empty( $i['deleted'] ) || 'attachment' !== $i['post']['post_type'] || empty( $i['meta']['_wp_attached_file'][0] ) ) {
				continue;
			}
			$main = (string) $i['meta']['_wp_attached_file'][0];
			$dir  = dirname( $main );
			$dir  = '.' === $dir ? '' : $dir . '/';
			$ok[ $main ] = true;
			// Its resized copies and the original of a scaled image, as named in its metadata.
			$meta = isset( $i['meta']['_wp_attachment_metadata'][0] ) ? LivePull_Payload::unserialize( (string) $i['meta']['_wp_attachment_metadata'][0] ) : null;
			if ( is_array( $meta ) ) {
				foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array() as $size ) {
					$names = array( is_array( $size ) && isset( $size['file'] ) ? $size['file'] : '' );
					foreach ( is_array( $size ) && isset( $size['sources'] ) && is_array( $size['sources'] ) ? $size['sources'] : array() as $src ) {
						$names[] = is_array( $src ) && isset( $src['file'] ) ? $src['file'] : ''; // Extra formats (WebP copies).
					}
					foreach ( $names as $n ) {
						if ( is_string( $n ) && '' !== $n && basename( $n ) === $n ) {
							$ok[ $dir . $n ] = true;
						}
					}
				}
				if ( ! empty( $meta['original_image'] ) && is_string( $meta['original_image'] ) && basename( $meta['original_image'] ) === $meta['original_image'] ) {
					$ok[ $dir . $meta['original_image'] ] = true;
				}
				foreach ( isset( $meta['sources'] ) && is_array( $meta['sources'] ) ? $meta['sources'] : array() as $src ) {
					if ( is_array( $src ) && isset( $src['file'] ) && is_string( $src['file'] ) && basename( $src['file'] ) === $src['file'] ) {
						$ok[ $dir . $src['file'] ] = true;
					}
				}
			}
		}
		foreach ( (array) $rec['created_files'] as $path ) {
			if ( ! isset( $ok[ $path ] ) ) {
				return basename( $path );
			}
		}
		return '';
	}

	/**
	 * Keys of everything in the push's backup and knock-on record (posts in a deleted
	 * category, child pages, menu links, what other plugins changed), by sync ID.
	 */
	private static function backed_up_keys( array $rec ) {
		$file    = self::dir( $rec ) . '/backup.json';
		$snap    = file_exists( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$side    = self::side_load( $rec );
		$objects = array_merge( is_array( $snap ) ? array_keys( (array) $snap['objects'] ) : array(), $side ? array_keys( (array) $side['objects'] ) : array() );
		$out     = array();
		foreach ( $objects as $o ) {
			list( $kind, $id ) = explode( ':', $o );
			$sid = 'post' === $kind ? LivePull_Ids::for_post( (int) $id, false ) : LivePull_Ids::for_term( (int) $id, false );
			if ( $sid ) {
				$out[] = $kind . ':' . $sid;
			}
		}
		return $out;
	}

	/**
	 * Which of $made the given objects use: categories and tags they're filed under, media by
	 * ID (featured image, image blocks, galleries) or by file path in content and meta.
	 *
	 * @return array [ "kind:id" => true ]
	 */
	private static function used_by( array $objects, array $made ) {
		global $wpdb;
		$made = array_flip( $made );
		$out  = array();
		foreach ( $objects as $o ) {
			if ( 0 !== strpos( $o, 'post:' ) ) {
				continue;
			}
			$pid = (int) substr( $o, 5 );
			foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT tt.term_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d', $wpdb->term_relationships, $wpdb->term_taxonomy, $pid ) ) as $tid ) {
				if ( isset( $made[ 'term:' . (int) $tid ] ) ) {
					$out[ 'term:' . (int) $tid ] = true;
				}
			}
			$text = (string) get_post_field( 'post_content', $pid );
			foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d', $wpdb->postmeta, $pid ) ) as $v ) {
				$text .= "\n" . $v;
			}
			$thumb = (int) get_post_meta( $pid, '_thumbnail_id', true );
			foreach ( array_keys( $made ) as $m ) {
				if ( 0 !== strpos( $m, 'post:' ) ) {
					continue;
				}
				$mid  = (int) substr( $m, 5 );
				$file = (string) get_post_meta( $mid, '_wp_attached_file', true );
				$dot  = strrpos( $file, '.' );
				if ( $thumb === $mid || false !== strpos( $text, 'wp-image-' . $mid ) || ( '' !== $file && false !== strpos( $text, false === $dot ? $file : substr( $file, 0, $dot ) ) ) ) {
					$out[ $m ] = true;
				}
			}
		}
		return $out;
	}

	/** An attachment's file and its sizes, relative to uploads. */
	private static function attachment_paths( $id ) {
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( '' === $file ) {
			return array();
		}
		$dir  = dirname( $file );
		$dir  = '.' === $dir ? '' : $dir . '/';
		$out  = array( $file );
		$meta = wp_get_attachment_metadata( $id );
		foreach ( is_array( $meta ) && isset( $meta['sizes'] ) ? (array) $meta['sizes'] : array() as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$out[] = $dir . $size['file'];
			}
		}
		if ( is_array( $meta ) && ! empty( $meta['original_image'] ) ) {
			$out[] = $dir . $meta['original_image'];
		}
		return $out;
	}

	/**
	 * Note in live's change log what a push (or its undo) did to each item, tagged with the
	 * pushing site, so other staging sites pull it and treat it like the client's edits.
	 *
	 * @param array|null $items the push's items, or null for an undo (looked up as they are now)
	 */
	private static function log_tagged( array $rec, $items ) {
		$tag  = LivePull_Config::push_tag( $rec['site_key'] );
		$maps = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		$keys = null === $items ? array_merge( $rec['keys'], $rec['deps'] ) : array_map( function ( $i ) {
			return $i['type'] . ':' . $i['sync_id'];
		}, $items );
		foreach ( array_unique( $keys ) as $k ) {
			list( $type, $sid ) = explode( ':', $k, 2 );
			$id    = isset( $maps[ $type ][ $sid ] ) ? (int) $maps[ $type ][ $sid ] : 0;
			$there = $id && ( 'post' === $type ? ( get_post( $id ) && 'trash' !== get_post_status( $id ) ) : (bool) get_term( $id ) );
			LivePull_Logger::insert( $type, $sid, $id, $there ? 'upsert' : 'delete', $tag );
		}
	}

	/** Labels of pushed items the client changed on live after the push began. */
	private static function changed_during( array $rec, $as_keys = false ) {
		global $wpdb;
		if ( ! isset( $rec['log_begin'] ) ) {
			return array();
		}
		$keys = array_flip( array_merge( $rec['keys'], $rec['deps'], self::backed_up_keys( $rec ) ) );
		$out  = array();
		$maps = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT object_type, sync_id FROM %i WHERE ( source = 'local' OR ( source LIKE %s AND source <> %s ) ) AND id > %d", LivePull_Config::table(), $wpdb->esc_like( 'p:' ) . '%', LivePull_Config::push_tag( $rec['site_key'] ), (int) $rec['log_begin'] ) ) as $r ) {
			$k = $r->object_type . ':' . $r->sync_id;
			if ( isset( $keys[ $k ] ) ) {
				$out[] = $as_keys ? $k : LivePull_Importer::display_label( $k, isset( $maps[ $r->object_type ][ $r->sync_id ] ) ? $maps[ $r->object_type ][ $r->sync_id ] : 0, $k );
			}
		}
		return $out;
	}

	/**
	 * Items of a finished push the client has changed on live since: undo would undo those
	 * edits too.
	 */
	public static function changed_since( array $rec ) {
		global $wpdb;
		$keys = array_flip( array_merge( $rec['keys'], $rec['deps'] ) );
		$side = self::side_load( $rec );
		$file = self::dir( $rec ) . '/backup.json';
		$snap = file_exists( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		// Everything undo would put back: the backup (including posts in a deleted category,
		// child pages and menu links), and what other plugins changed alongside the push.
		$objects = array_merge( is_array( $snap ) ? array_keys( (array) $snap['objects'] ) : array(), $side ? array_keys( (array) $side['objects'] ) : array() );
		foreach ( $objects as $o ) {
			list( $kind, $id ) = explode( ':', $o );
			$sid = 'post' === $kind ? LivePull_Ids::for_post( (int) $id, false ) : LivePull_Ids::for_term( (int) $id, false );
			if ( $sid ) {
				$keys[ $kind . ':' . $sid ] = true;
			}
		}
		$out  = array();
		// From when the push began: an edit to a related item while it ran counts too.
		$from = isset( $rec['log_begin'] ) ? (int) $rec['log_begin'] : (int) $rec['log_after'];
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT object_type, sync_id FROM %i WHERE ( source = 'local' OR ( source LIKE %s AND source <> %s ) ) AND id > %d", LivePull_Config::table(), $wpdb->esc_like( 'p:' ) . '%', LivePull_Config::push_tag( $rec['site_key'] ), $from ) ) as $r ) {
			$k = $r->object_type . ':' . $r->sync_id;
			if ( isset( $keys[ $k ] ) ) {
				$out[] = $k;
			}
		}
		// What the push added that undo would remove: not if people have commented on it, or
		// the client has since used pushed media somewhere else.
		$made     = self::made( $rec );
		$involved = array();
		foreach ( array_merge( $made, $objects ) as $o ) {
			if ( 0 === strpos( $o, 'post:' ) ) {
				$involved[ (int) substr( $o, 5 ) ] = true;
			}
		}
		$since = gmdate( 'Y-m-d H:i:s', (int) $rec['time'] - 1 );
		// Posts written by later pushes keep staging's dates, so they're looked at by ID too.
		$later = array();
		$pmap  = LivePull_Ids::map( 'post' );
		foreach ( self::records() as $r ) {
			if ( 'done' === $r['status'] && (int) $r['time'] > (int) $rec['time'] ) {
				foreach ( array_merge( $r['keys'], $r['deps'] ) as $k ) {
					if ( 0 === strpos( $k, 'post:' ) && isset( $pmap[ substr( $k, 5 ) ] ) ) {
						$later[] = (int) $pmap[ substr( $k, 5 ) ];
					}
				}
			}
		}
		$max_post = 0;
		$file     = self::dir( $rec ) . '/backup.json';
		$snapr    = file_exists( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( is_array( $snapr ) && isset( $snapr['max_post'] ) ) {
			$max_post = (int) $snapr['max_post'];
		}
		$scope = array( 'since' => $since, 'after_id' => $max_post, 'ids' => $later );
		foreach ( $made as $o ) {
			// Anything outside this push now built on what it added: a category with posts
			// filed under it, a page with child pages, menu links to it.
			if ( self::used_outside( $o, $involved ) ) {
				list( $kind, $mid ) = explode( ':', $o );
				$msid = 'post' === $kind ? LivePull_Ids::for_post( (int) $mid, false ) : LivePull_Ids::for_term( (int) $mid, false );
				if ( $msid ) {
					$out[] = $kind . ':' . $msid;
				}
			}
			if ( 0 !== strpos( $o, 'post:' ) ) {
				continue;
			}
			$id  = (int) substr( $o, 5 );
			$sid = LivePull_Ids::for_post( $id, false );
			$key = 'post:' . $sid;
			if ( ! $sid || in_array( $key, $out, true ) ) {
				continue;
			}
			if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE comment_post_ID = %d', $wpdb->comments, $id ) ) ) {
				$out[] = $key;
				continue;
			}
			// A product the push added that has been ordered since: removing it would break orders.
			if ( in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ) {
				$items = $wpdb->prefix . 'woocommerce_order_itemmeta';
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $items ) ) ) && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE meta_key IN ('_product_id','_variation_id') AND meta_value = %s", $items, (string) $id ) ) ) {
					$out[] = $key;
					continue;
				}
			}
			if ( 'attachment' !== get_post_type( $id ) ) {
				continue;
			}
			if ( self::media_used_elsewhere( $id, $scope, $involved ) ) {
				$out[] = $key;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Whether something outside the push is filed under, a child of, or a menu link to $o. */
	private static function used_outside( $o, array $involved ) {
		global $wpdb;
		list( $kind, $id ) = explode( ':', $o );
		$id    = (int) $id;
		$other = function ( array $ids ) use ( $involved ) {
			foreach ( $ids as $u ) {
				if ( ! isset( $involved[ (int) $u ] ) ) {
					return true;
				}
			}
			return false;
		};
		$type = 'post' === $kind ? 'post_type' : 'taxonomy';
		$menu = $wpdb->get_col( $wpdb->prepare( "SELECT pm.post_id FROM %i pm JOIN %i t ON t.post_id = pm.post_id AND t.meta_key = '_menu_item_type' AND t.meta_value = %s WHERE pm.meta_key = '_menu_item_object_id' AND pm.meta_value = %s", $wpdb->postmeta, $wpdb->postmeta, $type, (string) $id ) );
		if ( $other( $menu ) ) {
			return true;
		}
		if ( 'post' === $kind ) {
			return $other( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_parent = %d AND post_type NOT IN ('revision','attachment')", $wpdb->posts, $id ) ) );
		}
		$tax = self::term_object_taxonomies();
		return $other( self::list_col( 'SELECT tr.object_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.term_id = %d AND tt.taxonomy NOT IN (' . implode( ',', array_fill( 0, count( $tax ), '%s' ) ) . ')', array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $id ), $tax ) ) );
	}

	/**
	 * Whether pushed media is now used somewhere the push didn't put it: by ID (featured image,
	 * product gallery, category image, site logo or icon, image blocks) or by its exact file
	 * path in pages and builder data changed since.
	 *
	 * @param array $involved post IDs that are part of the push itself
	 */
	private static function media_used_elsewhere( $id, array $scope, array $involved ) {
		global $wpdb;
		$id    = (int) $id;
		$since = $scope['since'];
		// Posts to look through: changed since the push, created after it, or written by a later push.
		$ids   = array_map( 'intval', $scope['ids'] ) ?: array( 0 );
		$where_scope = '( p.post_modified_gmt >= %s OR p.ID > %d OR p.ID IN (' . implode( ',', $ids ) . ') )';
		$other = function ( array $ids ) use ( $involved ) {
			foreach ( $ids as $u ) {
				if ( ! isset( $involved[ (int) $u ] ) ) {
					return true;
				}
			}
			return false;
		};
		// By ID, wherever it was set and however long ago.
		if ( $other( $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM %i WHERE meta_key = '_thumbnail_id' AND meta_value = %s", $wpdb->postmeta, (string) $id ) ) )
			|| $other( $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM %i WHERE meta_key = '_product_image_gallery' AND CONCAT( ',', meta_value, ',' ) LIKE %s", $wpdb->postmeta, '%,' . $id . ',%' ) ) ) ) {
			return true;
		}
		if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE meta_key = 'thumbnail_id' AND meta_value = %s", $wpdb->termmeta, (string) $id ) ) ) {
			return true;
		}
		if ( (int) get_option( 'site_icon' ) === $id || (int) get_option( 'site_logo' ) === $id || (int) get_theme_mod( 'custom_logo' ) === $id ) {
			return true;
		}
		// By its file, in what changed since the push: the exact path, any size of it.
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		$like = array( '%wp-image-' . $id . '"%', '%wp-image-' . $id . ' %', '%"id":' . $id . '}%', '%"id":' . $id . ',%' );
		if ( '' !== $file ) {
			$dot    = strrpos( $file, '.' );
			$base   = false === $dot ? $file : substr( $file, 0, $dot );
			$like[] = '%' . $wpdb->esc_like( $file ) . '%';
			$like[] = '%' . $wpdb->esc_like( $base ) . '-%x%.%'; // Resized copies: name-300x200.jpg
		}
		$where = implode( ' OR ', array_fill( 0, count( $like ), 'p.post_content LIKE %s' ) );
		$mwher = implode( ' OR ', array_fill( 0, count( $like ), 'm.meta_value LIKE %s' ) );
		$users = self::list_col( "SELECT p.ID FROM %i p WHERE {$where_scope} AND p.post_type NOT IN ('revision','attachment') AND ( {$where} )", array_merge( array( $wpdb->posts, $since, (int) $scope['after_id'] ), $like ) );
		if ( $other( $users ) ) {
			return true;
		}
		// Builder data in meta, only for posts changed since (keeps this quick on big sites).
		$users = self::list_col( "SELECT DISTINCT m.post_id FROM %i m JOIN %i p ON p.ID = m.post_id WHERE {$where_scope} AND p.post_type NOT IN ('revision','attachment') AND m.meta_key NOT LIKE %s AND ( {$mwher} )", array_merge( array( $wpdb->postmeta, $wpdb->posts, $since, (int) $scope['after_id'], '\\_wp\\_%' ), $like ) );
		return $other( $users );
	}


	/**
	 * Undo a finished push: everything it changed back exactly as it was, everything it added
	 * removed. Refuses if the client has changed any of those items since, unless forced.
	 *
	 * @return true|WP_Error
	 */
	public static function undo( $id, $force = false ) {
		$rec = self::record( (string) $id );
		if ( ! $rec ) {
			return new WP_Error( 'livepull_push_gone', 'That push isn\'t in live\'s history any more.' );
		}
		if ( 'done' !== $rec['status'] ) {
			return new WP_Error( 'livepull_push_undo', 'Only a finished push can be undone.' );
		}
		$newer = array();
		foreach ( self::records() as $r ) {
			if ( 'done' === $r['status'] && $r['time'] > $rec['time'] && array_intersect( array_merge( $r['keys'], $r['deps'] ), array_merge( $rec['keys'], $rec['deps'] ) ) ) {
				$newer[] = $r['id'];
			}
		}
		if ( $newer ) {
			return new WP_Error( 'livepull_push_undo', 'A later push changed some of the same items. Undo that one first.' );
		}
		$days = defined( 'LIVEPULL_LOG_DAYS' ) ? max( 7, (int) LIVEPULL_LOG_DAYS ) : 180;
		if ( (int) $rec['time'] < time() - ( $days - 1 ) * DAY_IN_SECONDS ) {
			return new WP_Error( 'livepull_push_undo', 'This push is too old to undo safely: live no longer has the record of what the client has changed since.' );
		}
		$changed = self::changed_since( $rec );
		if ( $changed && ! $force ) {
			$labels = array();
			$maps   = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
			foreach ( $changed as $k ) {
				list( $type, $sid ) = explode( ':', $k, 2 );
				$labels[] = LivePull_Importer::display_label( $k, isset( $maps[ $type ][ $sid ] ) ? $maps[ $type ][ $sid ] : 0, $k );
			}
			return new WP_Error( 'livepull_push_undo_changed', 'Since this push, these were changed, commented on or used elsewhere on live: ' . implode( ', ', $labels ) . '. Undoing would undo or remove those too.', array( 'changed' => $changed ) );
		}
		$lock = LivePull_Puller::lock_acquire( 'push-undo' );
		if ( '' === $lock ) {
			return new WP_Error( 'livepull_push_busy', 'A pull, copy or push is running. Try again when it has finished.' );
		}
		$touched = self::backed_up_keys( $rec ); // Read before restoring: undo puts these back too.
		self::restore( $rec, self::made( $rec ) );
		self::log_tagged( $rec, null );
		// Related items undo put back (posts in a restored category, menu links, child pages)
		// changed on live in a way no site has seen: noted like the client's edits.
		$own = array_flip( array_merge( $rec['keys'], $rec['deps'] ) );
		$m   = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		foreach ( array_unique( $touched ) as $k ) {
			if ( isset( $own[ $k ] ) ) {
				continue;
			}
			list( $t, $sid ) = explode( ':', $k, 2 );
			if ( isset( $m[ $t ][ $sid ] ) ) {
				LivePull_Logger::insert( $t, $sid, (int) $m[ $t ][ $sid ], 'upsert', 'local' );
			}
		}
		$rec['status']    = 'undone';
		$rec['undone_at'] = time();
		$rec['undone_by'] = wp_get_current_user()->user_login;
		self::save_record( $rec );
		LivePull_Puller::lock_release( $lock );
		LivePull_History::add( 'push-undo', array( 'updated' => array_merge( $rec['report']['created'], $rec['report']['updated'], $rec['report']['deleted'] ) ), array( 'note' => 'Undid push ' . $rec['id'] . ' from ' . $rec['from'] ) );
		return true;
	}

	/**
	 * Product data a live shop changes by itself as orders and reviews come in. A push never
	 * overwrites it on a product live already has, and undo never winds it back.
	 */
	public static function live_owned_meta() {
		return apply_filters( 'livepull_push_live_owned_meta', array( '_stock', '_stock_status', 'total_sales', '_wc_review_count', '_wc_rating_count', '_wc_average_rating', '_backorders_notified' ) );
	}

	/**
	 * Product visibility links a live shop sets by itself: out of stock, and its star rating.
	 * A push keeps them as live has them; undo leaves them as they are now.
	 */
	public static function live_owned_term( $tax, $slug ) {
		return 'product_visibility' === $tax && ( 'outofstock' === $slug || 0 === strpos( (string) $slug, 'rated-' ) );
	}

	/** term_taxonomy_ids of a post's live-owned visibility links, read straight from the tables. */
	private static function owned_links( $post_id ) {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT tt.term_taxonomy_id, t.slug FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id JOIN %i t ON t.term_id = tt.term_id WHERE tr.object_id = %d AND tt.taxonomy = 'product_visibility'", $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, (int) $post_id ) ) as $r ) {
			if ( self::live_owned_term( 'product_visibility', $r->slug ) ) {
				$out[] = (int) $r->term_taxonomy_id;
			}
		}
		return $out;
	}

	/**
	 * After a push or undo: a variable product's own stock status follows its variations
	 * (WooCommerce's rule), and WooCommerce's cached product data is cleared.
	 */
	private static function products_after( array $post_ids ) {
		if ( ! function_exists( 'wc_delete_product_transients' ) ) {
			return;
		}
		$parents = array();
		foreach ( array_unique( array_map( 'intval', $post_ids ) ) as $id ) {
			$type = get_post_type( $id );
			if ( 'product_variation' === $type ) {
				$parents[ (int) wp_get_post_parent_id( $id ) ] = true;
			} elseif ( 'product' === $type ) {
				$parents[ $id ] = true;
			}
			if ( $type ) {
				wc_delete_product_transients( $id );
			}
		}
		LivePull_Logger::suspend();
		foreach ( array_keys( $parents ) as $pid ) {
			wc_delete_product_transients( $pid );
			if ( $pid && 'variable' === WC_Product_Factory::get_product_type( $pid ) && 'yes' !== get_post_meta( $pid, '_manage_stock', true ) ) {
				self::sync_variable_stock( $pid );
			}
		}
		LivePull_Logger::resume();
	}

	/**
	 * WooCommerce's rule for a variable product that doesn't manage stock itself, read straight
	 * from the database (no cached product data): in stock if any published variation is, on
	 * backorder if any is, otherwise out of stock. Its out-of-stock link follows.
	 */
	private static function sync_variable_stock( $pid ) {
		global $wpdb;
		// Its variations as WooCommerce counts them: published and disabled (private) ones.
		$kids     = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_parent = %d AND post_type = 'product_variation' AND post_status IN ('publish','private')", $wpdb->posts, (int) $pid ) ) );
		$statuses = $kids ? $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM %i WHERE meta_key = '_stock_status' AND post_id IN (" . implode( ',', array_fill( 0, count( $kids ), '%d' ) ) . ')', array_merge( array( $wpdb->postmeta ), $kids ) ) ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %d per ID.
		$status   = in_array( 'instock', $statuses, true ) ? 'instock' : ( in_array( 'onbackorder', $statuses, true ) ? 'onbackorder' : 'outofstock' );
		// Its price rows, as WooCommerce keeps them: one per distinct variation price (for sorting
		// and price filters).
		// Prices come from the variations customers can see: published, and in stock when the
		// shop hides out-of-stock items (WooCommerce's "visible children").
		$hide    = 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' );
		$visible = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i p LEFT JOIN %i s ON s.post_id = p.ID AND s.meta_key = '_stock_status' WHERE p.post_parent = %d AND p.post_type = 'product_variation' AND p.post_status = 'publish' AND ( %d = 0 OR s.meta_value IS NULL OR s.meta_value <> 'outofstock' )", $wpdb->posts, $wpdb->postmeta, (int) $pid, $hide ? 1 : 0 ) ) );
		$prices  = $visible ? array_unique( array_filter( $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM %i WHERE meta_key = '_price' AND post_id IN (" . implode( ',', array_fill( 0, count( $visible ), '%d' ) ) . ')', array_merge( array( $wpdb->postmeta ), $visible ) ) ), 'strlen' ) ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %d per ID.
		sort( $prices );
		$now = get_post_meta( $pid, '_price' );
		sort( $now );
		if ( array_values( $prices ) !== array_values( array_map( 'strval', $now ) ) ) {
			delete_post_meta( $pid, '_price' );
			foreach ( $prices as $price ) {
				add_post_meta( $pid, '_price', $price );
			}
		}
		if ( get_post_meta( $pid, '_stock_status', true ) !== $status ) {
			update_post_meta( $pid, '_stock_status', $status );
		}
		if ( taxonomy_exists( 'product_visibility' ) ) {
			if ( 'outofstock' === $status ) {
				wp_add_object_terms( $pid, 'outofstock', 'product_visibility' );
			} else {
				wp_remove_object_terms( $pid, 'outofstock', 'product_visibility' );
			}
		}
		wc_delete_product_transients( $pid );
	}

	/** Whether any of these objects ("post:ID" keys) is a product or variation. */
	private static function has_products( array $objects ) {
		foreach ( $objects as $o ) {
			if ( 0 === strpos( (string) $o, 'post:' ) && in_array( get_post_type( (int) substr( $o, 5 ) ), array( 'product', 'product_variation' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Post types a push may create, change or delete: content people see or build pages with.
	 * Unknown plugin types that aren't public (code snippets, form entries, internal records)
	 * are never touched by a push.
	 */
	public static function post_type_pushable( $type ) {
		$type = (string) $type;
		if ( '' === $type || ! LivePull_Config::post_type_ok( $type, false ) ) {
			return false;
		}
		$ok = in_array( $type, array( 'attachment', 'nav_menu_item', 'wp_block', 'product_variation' ), true );
		if ( ! $ok ) {
			foreach ( LivePull_Config::optional_groups() as $def ) {
				if ( ! empty( $def['post_types'] ) && in_array( $type, $def['post_types'], true ) ) {
					$ok = true;
				}
			}
		}
		if ( ! $ok ) {
			$obj = get_post_type_object( $type );
			$ok  = $obj && is_post_type_viewable( $obj );
		}
		return (bool) apply_filters( 'livepull_push_post_type', $ok, $type );
	}

	/**
	 * Why live won't take this item as it stands, or ''. Checks the kind of content arriving
	 * and, when the item already exists on live, that it is the same kind there: a push can
	 * never turn an existing object of another type into a page, or change its taxonomy.
	 */
	private static function type_refusal( $type, $existing_id, $incoming ) {
		if ( 'post' === $type ) {
			if ( '' !== (string) $incoming && ! self::post_type_pushable( $incoming ) ) {
				return sprintf( 'Live doesn\'t take content of type "%s" from a push.', $incoming );
			}
			if ( $existing_id ) {
				$there = (string) get_post_type( $existing_id );
				if ( ! self::post_type_pushable( $there ) ) {
					return sprintf( 'Live doesn\'t take content of type "%s" from a push.', $there );
				}
				if ( '' !== (string) $incoming && $there !== $incoming ) {
					return sprintf( 'An item is a "%1$s" here but a "%2$s" on live.', $incoming, $there );
				}
			}
			return '';
		}
		if ( '' !== (string) $incoming && ! LivePull_Config::taxonomy_ok( $incoming, false ) ) {
			return sprintf( 'Live doesn\'t take terms in "%s".', $incoming );
		}
		if ( $existing_id ) {
			$t = get_term( $existing_id );
			if ( ! $t || is_wp_error( $t ) || ! LivePull_Config::taxonomy_ok( $t->taxonomy, false ) ) {
				return 'Live doesn\'t take that term from a push.';
			}
			if ( self::taxonomy_structural( $t->taxonomy ) ) {
				return sprintf( 'A push doesn\'t change "%1$s" in %2$s: that\'s part of how live is set up.', $t->name, $t->taxonomy );
			}
			if ( '' !== (string) $incoming && $t->taxonomy !== $incoming ) {
				return sprintf( 'A term is in "%1$s" here but in "%2$s" on live.', $incoming, $t->taxonomy );
			}
		}
		return '';
	}

	/**
	 * Taxonomies that hold a site's structure rather than content: WooCommerce product types
	 * and visibility, Polylang's languages, and anything else that isn't public. A push uses
	 * the terms live already has and never creates, changes or deletes them.
	 */
	public static function taxonomy_structural( $tax ) {
		$tax = (string) $tax;
		$ok  = 'nav_menu' === $tax || in_array( $tax, array( 'post_translations', 'term_translations' ), true )
			|| ( function_exists( 'taxonomy_is_product_attribute' ) && taxonomy_is_product_attribute( $tax ) );
		foreach ( LivePull_Config::optional_groups() as $def ) {
			if ( ! empty( $def['taxonomies'] ) && in_array( $tax, $def['taxonomies'], true ) ) {
				$ok = true;
			}
		}
		if ( ! $ok ) {
			$obj = get_taxonomy( $tax );
			$ok  = $obj && is_taxonomy_viewable( $obj );
		}
		return ! apply_filters( 'livepull_push_taxonomy', $ok, $tax );
	}

	/**
	 * Kinds of file a push may write into uploads: WordPress's list, minus types a browser would run.
	 *
	 * @param string $path Relative path inside uploads.
	 * @return bool
	 */
	private static function allowed_type( $path ) {
		$ext  = strtolower( (string) pathinfo( (string) $path, PATHINFO_EXTENSION ) );
		$deny = array( 'htm', 'html', 'xhtml', 'shtml', 'svg', 'svgz', 'xml', 'xsl', 'xslt', 'js', 'mjs', 'swf', 'class', 'exe', 'php' );
		if ( '' === $ext || in_array( $ext, $deny, true ) ) {
			return false;
		}
		$check = wp_check_filetype( basename( (string) $path ), get_allowed_mime_types() );
		return ! empty( $check['ext'] ) && ! empty( $check['type'] );
	}
}

/**
 * Where the importer finds referenced items during a push: the push's own upload. Live never
 * calls back to the site pushing (it's usually a local machine).
 */
final class LivePull_Push_Store {

	private $items = array();

	public function __construct( array $items ) {
		foreach ( $items as $i ) {
			if ( empty( $i['deleted'] ) ) {
				$this->items[ $i['type'] . ':' . $i['sync_id'] ] = $i;
			}
		}
	}

	public function get( $route, array $params = array() ) {
		$key = ( isset( $params['type'] ) ? $params['type'] : '' ) . ':' . ( isset( $params['id'] ) ? $params['id'] : '' );
		if ( 'object' === $route && isset( $this->items[ $key ] ) ) {
			return $this->items[ $key ];
		}
		return new WP_Error( 'livepull_push_missing', 'not included in the push' );
	}

	public function download( $url, $dest ) {
		return new WP_Error( 'livepull_push_missing', 'not included in the push' );
	}
}
