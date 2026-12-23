<?php
defined( 'ABSPATH' ) || exit;

// LivePull's job is moving content between databases, so it reads and writes tables directly
// (always through $wpdb with prepared values). Results are never cached on purpose: each read
// must see the database as it is right now.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Read-only endpoints on live, protected by the shared LIVEPULL_SECRET.
 *
 * Called via ?rest_route=/livepull/v1/... so they work with any permalink setting.
 */
final class LivePull_Rest {

	const NS = 'livepull/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'no_cache' ), 10, 3 );
		// Security plugins that switch the REST API off for visitors: let our routes through
		// when the request carries the right key (they are still checked again by authorise()).
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'allow_keyed' ), 999 );
	}

	/**
	 * Is this request for one of LivePull's own routes? Looks only at the route itself (the
	 * path after the REST prefix, or the rest_route parameter), never the query string, so a
	 * key can't be used to get past another plugin's REST lock on other routes.
	 */
	private static function is_ours() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check; the request is authenticated by its key.
		if ( isset( $_GET['rest_route'] ) ) {
			$route = sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} else {
			$path   = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
			$prefix = trailingslashit( (string) wp_parse_url( home_url( '/' . rest_get_url_prefix() . '/' ), PHP_URL_PATH ) ); // e.g. /wp-json/ or /sub/wp-json/
			$route  = 0 === strpos( $path, $prefix ) ? '/' . substr( $path, strlen( $prefix ) ) : '';
		}
		return 0 === strpos( '/' . ltrim( $route, '/' ), '/livepull/v1/' );
	}

	public static function allow_keyed( $result ) {
		if ( ! is_wp_error( $result ) || ! self::is_ours() ) {
			return $result;
		}
		$secret = LivePull_Config::secret();
		$given  = isset( $_SERVER['HTTP_X_LIVEPULL_KEY'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_LIVEPULL_KEY'] ) ) : '';
		if ( strlen( $secret ) >= 32 && '' !== $given && hash_equals( $secret, $given ) ) {
			return true;
		}
		// The push key (checked again, in full, by LivePull_Push::authorise()).
		$push = isset( $_SERVER['HTTP_X_LIVEPULL_PUSH_KEY'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_LIVEPULL_PUSH_KEY'] ) ) : '';
		$s    = LivePull_Push::settings();
		return ( '' !== $push && ! empty( $s['hash'] ) && hash_equals( (string) $s['hash'], hash( 'sha256', $push ) ) ) ? true : $result;
	}

	public static function no_cache( $response, $server, $request ) {
		if ( 0 === strpos( $request->get_route(), '/' . self::NS ) && $response instanceof WP_REST_Response ) {
			$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private' );
			$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
			$response->header( 'CDN-Cache-Control', 'no-store' );
		}
		return $response;
	}

	public static function routes() {
		$auth = array( __CLASS__, 'authorise' );

		register_rest_route( self::NS, '/status', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'status' ),
			'permission_callback' => $auth,
		) );

		register_rest_route( self::NS, '/changes', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'changes' ),
			'permission_callback' => $auth,
			'args'                => array(
				'after' => array( 'type' => 'integer', 'default' => 0 ),
				'limit' => array( 'type' => 'integer', 'default' => 50 ),
			),
		) );

		register_rest_route( self::NS, '/scan', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'scan' ),
			'permission_callback' => $auth,
			'args'                => array(
				'since' => array( 'type' => 'string', 'required' => true ),
				'after' => array( 'type' => 'integer', 'default' => 0 ),
				'limit' => array( 'type' => 'integer', 'default' => 50 ),
			),
		) );

		$full = function ( $cb ) {
			return function ( WP_REST_Request $r ) use ( $cb ) {
				if ( ! LivePull_Full::allowed() ) {
					return new WP_Error( 'livepull_full_off', 'Full copies are switched off on this site.', array( 'status' => 403 ) );
				}
				if ( ! LivePull_Full::accept_token( (string) $r->get_header( 'x-livepull-full-copy' ) ) ) {
					return new WP_Error( 'livepull_full_token', 'Copy everything needs the one-hour grant code from LivePull on live, as well as the connection key.', array( 'status' => 403 ) );
				}
				return call_user_func( $cb, $r );
			};
		};
		// Plugins: live's list (connection key), and one plugin's files (key + approved grant).
		register_rest_route( self::NS, '/plugins', array(
			'methods'             => 'GET',
			'callback'            => array( 'LivePull_Plugins', 'rest_list' ),
			'permission_callback' => $auth,
		) );
		if ( LivePull_Plugins::files_from_live() ) {
			register_rest_route( self::NS, '/plugin-zip', array(
				'methods'             => 'GET',
				'callback'            => array( 'LivePull_Plugin_Files', 'rest_zip' ),
				'permission_callback' => $auth,
				'args'                => array( 'plugin' => array( 'type' => 'string', 'required' => true ) ),
			) );
		}
		// One-click Copy everything: ask, then wait for an administrator on live to approve.
		register_rest_route( self::NS, '/full-request', array(
			'methods'             => 'GET',
			'callback'            => array( 'LivePull_Full', 'rest_request' ),
			'permission_callback' => $auth,
			'args'                => array(
				'site'    => array( 'type' => 'string', 'default' => '' ),
				'purpose' => array( 'type' => 'string', 'default' => 'plugins', 'enum' => array( 'copy', 'plugins' ) ),
			),
		) );
		register_rest_route( self::NS, '/full-request-status', array(
			'methods'             => 'GET',
			'callback'            => array( 'LivePull_Full', 'rest_request_status' ),
			'permission_callback' => $auth,
			'args'                => array( 'id' => array( 'type' => 'string', 'required' => true ) ),
		) );
		register_rest_route( self::NS, '/db-tables', array( 'methods' => 'GET', 'callback' => $full( array( 'LivePull_Full', 'rest_tables' ) ), 'permission_callback' => $auth ) );
		register_rest_route( self::NS, '/db-rows', array( 'methods' => 'GET', 'callback' => $full( array( 'LivePull_Full', 'rest_rows' ) ), 'permission_callback' => $auth ) );
		register_rest_route( self::NS, '/files', array( 'methods' => 'GET', 'callback' => $full( array( 'LivePull_Full', 'rest_files' ) ), 'permission_callback' => $auth ) );
		register_rest_route(
			self::NS,
			'/db-done',
			array(
				'methods'             => 'GET',
				'callback'            => array( 'LivePull_Full', 'rest_done' ),
				'permission_callback' => $auth,
			)
		);

		register_rest_route( self::NS, '/object', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'object' ),
			'permission_callback' => $auth,
			'args'                => array(
				'type' => array( 'type' => 'string', 'enum' => array( 'post', 'term', 'option', 'comment' ), 'required' => true ),
				'id'   => array( 'type' => 'string', 'required' => true ),
			),
		) );
	}

	public static function authorise( WP_REST_Request $request ) {
		$secret = LivePull_Config::secret();
		if ( strlen( $secret ) < 32 ) {
			return new WP_Error( 'livepull_not_configured', 'LIVEPULL_SECRET is missing or shorter than 32 characters on this site.', array( 'status' => 503 ) );
		}
		$given = (string) $request->get_header( 'x-livepull-key' );
		if ( '' === $given || ! hash_equals( $secret, $given ) ) {
			return new WP_Error( 'livepull_forbidden', 'Invalid sync key.', array( 'status' => 403 ) );
		}
		LivePull_Config::maybe_install();
		return true;
	}

	private static function limit( WP_REST_Request $r ) {
		return max( 1, min( 200, (int) $r['limit'] ) );
	}

	public static function status( $r = null ) {
		global $wpdb;
		$uploads = wp_get_upload_dir();
		LivePull_Ids::maybe_backfill();
		// How many items a pull from the asking site would bring: the client's edits and other
		// sites' pushes after its place in the list, never LivePull's own records of pushes and
		// undos (those make the raw numbers run ahead), and never log rows a pull would skip.
		$last_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', LivePull_Config::table() ) );
		$waiting = null;
		if ( $r instanceof WP_REST_Request && null !== $r['after'] ) {
			$after = max( 0, (int) $r['after'] );
			// A very long way behind (e.g. never pulled on a busy site): skip the count and let
			// the site show the raw gap, rather than scan a huge log on every status check.
			if ( $last_id - $after <= 20000 ) {
				// Same rows as changes(), comments included only for sites that pull them.
				// Then drop rows a pull would skip (see count_pulled_rows()). Works on SQLite.
				// A failure must not print a database error into the reply on debug sites.
				$quiet = $wpdb->suppress_errors( true );
				$rows  = $wpdb->get_results( $wpdb->prepare(
					"SELECT id, object_type, sync_id, object_id, action FROM %i
					 WHERE id > %d AND ( source = 'local' OR ( source LIKE %s AND source <> %s ) ) AND action IN ('upsert','delete') AND object_type <> %s
					 ORDER BY id ASC",
					LivePull_Config::table(),
					$after,
					$wpdb->esc_like( 'p:' ) . '%',
					LivePull_Config::push_tag( (string) $r->get_header( 'X-LivePull-Site' ) ),
					empty( $r['comments'] ) ? 'comment' : ''
				) );
				$waiting = ( null === $rows || $wpdb->last_error ) ? null : self::count_pulled_rows( $rows );
				$wpdb->suppress_errors( $quiet );
			}
		}
		return array(
			'waiting'        => $waiting,
			'version'        => LivePull_Config::VERSION,
			'site_key'       => LivePull_Config::site_key(),
			'home'           => home_url(),
			'siteurl'        => site_url(),
			'upload_baseurl' => $uploads['baseurl'],
			'last_id'        => $last_id,
			'min_id'         => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(id) FROM %i', LivePull_Config::table() ) ),
			'recording_since' => (string) get_option( 'livepull_installed', '' ),
			'network'         => is_multisite(),
			'full_copy'       => LivePull_Full::allowed(),
			'wp_version'      => get_bloginfo( 'version' ),
			'paths'           => ( $r instanceof WP_REST_Request && LivePull_Full::accept_token( (string) $r->get_header( 'x-livepull-full-copy' ) ) ) ? LivePull_Config::paths() : array(),
		);
	}

	/** Changes recorded in the log after a cursor. */
	public static function changes( WP_REST_Request $r ) {
		global $wpdb;
		$after = max( 0, (int) $r['after'] );
		$limit = self::limit( $r );
		// Comments (with commenters' names and emails) only go to sites that pull them.
		$skip  = empty( $r['comments'] ) ? 'comment' : '';
		// The client's edits, plus what other staging sites pushed (never this site's own pushes).
		$own   = LivePull_Config::push_tag( (string) $r->get_header( 'X-LivePull-Site' ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, object_type, sync_id, object_id, action, source, user_id, created_at FROM %i
				 WHERE id > %d AND ( source = 'local' OR ( source LIKE %s AND source <> %s ) ) AND action IN ('upsert','delete') AND object_type <> %s
				 ORDER BY id ASC LIMIT %d",
				LivePull_Config::table(),
				$after,
				$wpdb->esc_like( 'p:' ) . '%',
				$own,
				$skip,
				$limit + 1
			)
		);
		$has_more = count( $rows ) > $limit;
		$rows     = array_slice( $rows, 0, $limit );
		$last_id  = $rows ? (int) end( $rows )->id : $after;

		// Latest action per object wins within the page; everyone who edited it is noted.
		$latest  = array();
		$editors = array();
		foreach ( $rows as $row ) {
			$k            = $row->object_type . ':' . $row->sync_id;
			$latest[ $k ] = $row;
			if ( 'local' === $row->source && (int) $row->user_id > 0 ) {
				$editors[ $k ][ (int) $row->user_id ] = true;
			}
		}

		$items = array();
		foreach ( $latest as $row ) {
			$item = self::payload_for_row( $row );
			if ( $item ) {
				// Who made the change on this site (so the other site can show and pick by person).
				$k              = $row->object_type . ':' . $row->sync_id;
				$item['by']     = 'local' === $row->source ? self::user_name( (int) $row->user_id ) : '';
				$item['by_all'] = isset( $editors[ $k ] ) ? array_values( array_filter( array_map( array( __CLASS__, 'user_name' ), array_keys( $editors[ $k ] ) ) ) ) : array();
				$item['last_change'] = self::last_change( $row );
				$items[]        = $item;
			}
		}

		return array( 'items' => $items, 'last_id' => $last_id, 'has_more' => $has_more );
	}

	/**
	 * Who made a recorded change, and when (shown next to conflicts on the other site).
	 *
	 * @param object $row Change log row (source, user_id and created_at).
	 * @return array{by:string,at:int}
	 */
	public static function last_change( $row ) {
		return array(
			'by' => ! isset( $row->source ) || 'local' === $row->source ? self::user_name( (int) $row->user_id ) : '',
			'at' => (int) strtotime( $row->created_at . ' UTC' ),
		);
	}

	/**
	 * Add who last changed each item here, and when, to items that weren't read from the change
	 * log. Items with no recorded change are left as they are.
	 *
	 * @param array[]         $items Payloads.
	 * @param WP_REST_Request $r     Incoming request (the asking site's own pushes don't count).
	 * @return array[]
	 */
	private static function with_last_change( array $items, WP_REST_Request $r ) {
		global $wpdb;
		$own  = LivePull_Config::push_tag( (string) $r->get_header( 'X-LivePull-Site' ) );
		$last = array();
		foreach ( array_chunk( array_values( array_unique( wp_list_pluck( $items, 'sync_id' ) ) ), 200 ) as $sids ) {
			$in = implode( ',', array_fill( 0, count( $sids ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is one %s placeholder per ID.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT l.object_type, l.sync_id, l.source, l.user_id, l.created_at FROM %i l
					 INNER JOIN ( SELECT MAX(id) AS id FROM %i WHERE sync_id IN ($in) AND ( source = 'local' OR ( source LIKE %s AND source <> %s ) ) AND action IN ('upsert','delete') GROUP BY object_type, sync_id ) m ON m.id = l.id",
					array_merge( array( LivePull_Config::table(), LivePull_Config::table() ), $sids, array( $wpdb->esc_like( 'p:' ) . '%', $own ) )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $rows as $row ) {
				$last[ $row->object_type . ':' . $row->sync_id ] = self::last_change( $row );
			}
		}
		foreach ( $items as $i => $item ) {
			$k = $item['type'] . ':' . $item['sync_id'];
			if ( isset( $last[ $k ] ) ) {
				$items[ $i ]['last_change'] = $last[ $k ];
			}
		}
		return $items;
	}

	/**
	 * A user's display name, for "changed by" (empty if unknown or the user has gone).
	 *
	 * @param int $id User ID.
	 * @return string
	 */
	public static function user_name( $id ) {
		static $names = array();
		if ( $id <= 0 ) {
			return '';
		}
		if ( ! isset( $names[ $id ] ) ) {
			$u            = get_userdata( $id );
			$names[ $id ] = $u ? trim( html_entity_decode( wp_strip_all_tags( (string) $u->display_name ), ENT_QUOTES, 'UTF-8' ) ) : '';
		}
		return $names[ $id ];
	}

	/**
	 * How many distinct log objects in $rows a pull would actually bring. Latest action
	 * per object wins (as in changes()). Skips settings not on the pulled list, auto-drafts,
	 * excluded post types and taxonomies, and unknown object types. Deletions of missing
	 * objects still count (they go out as tombstones).
	 *
	 * @param array<int,object> $rows Log rows, oldest first.
	 */
	private static function count_pulled_rows( array $rows ) {
		$latest = array();
		foreach ( $rows as $row ) {
			$latest[ $row->object_type . ':' . $row->sync_id ] = $row;
		}
		$opt_map  = null;
		$post_map = null;
		$term_map = null;
		$n        = 0;
		foreach ( $latest as $row ) {
			if ( self::row_is_pulled( $row, $opt_map, $post_map, $term_map ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Would changes() send a payload for this log row?
	 *
	 * @param object     $row      A livepull_log row.
	 * @param array|null $opt_map  Cached option_map(), filled on first option row.
	 * @param array|null $post_map Cached post sid => id, filled on first post row.
	 * @param array|null $term_map Cached term sid => id, filled on first term row.
	 */
	private static function row_is_pulled( $row, &$opt_map = null, &$post_map = null, &$term_map = null ) {
		$type = $row->object_type;
		if ( ! in_array( $type, array( 'post', 'term', 'option', 'comment' ), true ) ) {
			return false;
		}
		if ( 'option' === $type ) {
			if ( 'delete' === $row->action ) {
				return true;
			}
			if ( null === $opt_map ) {
				$opt_map = self::option_map();
			}
			return isset( $opt_map[ $row->sync_id ] );
		}
		if ( 'comment' === $type ) {
			return true;
		}
		if ( 'post' === $type ) {
			if ( null === $post_map ) {
				$post_map = LivePull_Ids::map( 'post' );
			}
			$id   = isset( $post_map[ $row->sync_id ] ) ? (int) $post_map[ $row->sync_id ] : 0;
			$post = $id ? get_post( $id ) : null;
			return $post ? ( 'auto-draft' !== $post->post_status && LivePull_Config::recordable_post_type( $post->post_type ) ) : true;
		}
		if ( 'term' === $type ) {
			if ( null === $term_map ) {
				$term_map = LivePull_Ids::map( 'term' );
			}
			$id   = isset( $term_map[ $row->sync_id ] ) ? (int) $term_map[ $row->sync_id ] : 0;
			$term = $id ? get_term( $id ) : null;
			return ( $term && ! is_wp_error( $term ) ) ? LivePull_Config::recordable_taxonomy( $term->taxonomy ) : true;
		}
		return false;
	}

	/** sync ID => option name, for every pulled option on this site. */
	private static function option_map() {
		$map = array();
		foreach ( LivePull_Config::pulled_option_names() as $n ) {
			$map[ LivePull_Config::option_sid( $n ) ] = $n;
		}
		return $map;
	}

	private static function payload_for_row( $row ) {
		if ( ! in_array( $row->object_type, array( 'post', 'term', 'option', 'comment' ), true ) ) {
			return null;
		}
		if ( 'option' === $row->object_type ) {
			$map = self::option_map();
			if ( isset( $map[ $row->sync_id ] ) ) {
				return LivePull_Exporter::option( $map[ $row->sync_id ] );
			}
			return 'delete' === $row->action ? LivePull_Exporter::tombstone( 'option', $row->sync_id ) : null;
		}
		if ( 'comment' === $row->object_type ) {
			$map = LivePull_Ids::map( 'comment' );
			$c   = isset( $map[ $row->sync_id ] ) ? LivePull_Exporter::comment( $map[ $row->sync_id ] ) : null;
			return $c ? $c : LivePull_Exporter::tombstone( 'comment', $row->sync_id );
		}
		if ( 'delete' === $row->action ) {
			// Only a tombstone if it really is gone (it may have been restored since).
			$map = LivePull_Ids::map( $row->object_type );
			if ( isset( $map[ $row->sync_id ] ) ) {
				$row->action = 'upsert';
				$row->object_id = $map[ $row->sync_id ];
			} else {
				return LivePull_Exporter::tombstone( $row->object_type, $row->sync_id );
			}
		}
		// Look the object up by sync ID in case its row ID is stale. If it no longer exists,
		// it was deleted (whatever the log says last), so send a deletion.
		$id = (int) $row->object_id;
		if ( 'post' === $row->object_type ) {
			if ( LivePull_Ids::for_post( $id, false ) !== $row->sync_id ) {
				$map = LivePull_Ids::map( 'post' );
				$id  = isset( $map[ $row->sync_id ] ) ? $map[ $row->sync_id ] : 0;
			}
			return ( $id && get_post( $id ) ) ? LivePull_Exporter::post( $id ) : LivePull_Exporter::tombstone( 'post', $row->sync_id );
		}
		if ( LivePull_Ids::for_term( $id, false ) !== $row->sync_id ) {
			$map = LivePull_Ids::map( 'term' );
			$id  = isset( $map[ $row->sync_id ] ) ? $map[ $row->sync_id ] : 0;
		}
		$term = $id ? get_term( $id ) : null;
		return ( $term && ! is_wp_error( $term ) ) ? LivePull_Exporter::term( $id ) : LivePull_Exporter::tombstone( 'term', $row->sync_id );
	}

	/**
	 * Catch-up mode for sites where the plugin was installed on live AFTER the local copy
	 * was taken: everything modified since a date (posts), plus all terms on the first page.
	 */
	public static function scan( WP_REST_Request $r ) {
		global $wpdb;
		$since = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $r['since'] ) ? strtotime( (string) $r['since'] . ' 00:00:00 UTC' ) : false;
		if ( false === $since ) {
			return new WP_Error( 'livepull_bad_date', 'Use YYYY-MM-DD for since.', array( 'status' => 400 ) );
		}
		$after = max( 0, (int) $r['after'] );
		$limit = self::limit( $r );
		$types = get_post_types();
		$types = array_values( array_filter( $types, array( 'LivePull_Config', 'recordable_post_type' ) ) );
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is one %s placeholder per post type.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE ID > %d AND post_modified_gmt >= %s AND post_status <> 'auto-draft' AND post_type IN ($in)
				 ORDER BY ID ASC LIMIT %d",
				array_merge( array( $after, gmdate( 'Y-m-d H:i:s', $since ) ), $types, array( $limit + 1 ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$has_more = count( $ids ) > $limit;
		$ids      = array_slice( $ids, 0, $limit );

		$items  = array();
		$cafter = max( 0, (int) $r['cafter'] );
		// Settings and terms once, on the very first page. Later pages can still have
		// $after = 0 (no posts changed, only comments), so the comment cursor counts too.
		if ( 0 === $after && 0 === $cafter ) {
			foreach ( LivePull_Config::pulled_option_names() as $n ) {
				$item = LivePull_Exporter::option( $n );
				if ( $item && empty( $item['deleted'] ) ) {
					$items[] = $item;
				}
			}
			$taxes = array_values( array_filter( get_taxonomies(), array( 'LivePull_Config', 'recordable_taxonomy' ) ) );
			$terms = get_terms( array( 'taxonomy' => $taxes, 'hide_empty' => false, 'fields' => 'ids' ) );
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $tid ) {
					$item = LivePull_Exporter::term( $tid );
					if ( $item ) {
						$items[] = $item;
					}
				}
			}
		}
		foreach ( $ids as $id ) {
			$item = LivePull_Exporter::post( $id );
			if ( $item ) {
				$items[] = $item;
			}
		}
		// Comments made since the date, a page at a time alongside the posts (only for
		// sites that pull comments). They come after the posts in each page, so their
		// posts are already there.
		$cmore  = false;
		if ( ! empty( $r['comments'] ) ) {
			$cids  = $wpdb->get_col( $wpdb->prepare(
				"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_ID > %d AND comment_date_gmt >= %s AND comment_approved IN ('0','1') ORDER BY comment_ID ASC LIMIT %d",
				$cafter,
				gmdate( 'Y-m-d H:i:s', $since ),
				$limit + 1
			) );
			$cmore = count( $cids ) > $limit;
			$cids  = array_slice( $cids, 0, $limit );
			foreach ( $cids as $cid ) {
				$item = LivePull_Exporter::comment( $cid );
				if ( $item ) {
					$items[] = $item;
				}
			}
			$cafter = $cids ? (int) end( $cids ) : $cafter;
		}
		return array(
			'items'          => self::with_last_change( $items, $r ),
			'last_id'        => $ids ? (int) end( $ids ) : $after,
			'has_more'       => $has_more || $cmore,
			'comments_after' => $cafter,
		);
	}

	public static function object( WP_REST_Request $r ) {
		$type = $r['type'];
		if ( 'option' === $type ) {
			$map  = self::option_map();
			$item = isset( $map[ (string) $r['id'] ] ) ? LivePull_Exporter::option( $map[ (string) $r['id'] ] ) : null;
			return $item ? self::with_last_change( array( $item ), $r )[0] : new WP_Error( 'livepull_not_found', 'Not found.', array( 'status' => 404 ) );
		}
		if ( ! in_array( $type, array( 'post', 'term', 'comment' ), true ) ) {
			return new WP_Error( 'livepull_not_found', 'Not found.', array( 'status' => 404 ) );
		}
		$map  = LivePull_Ids::map( $type );
		$sid  = (string) $r['id'];
		if ( ! isset( $map[ $sid ] ) ) {
			return new WP_Error( 'livepull_not_found', 'Not found.', array( 'status' => 404 ) );
		}
		$item = 'post' === $type ? LivePull_Exporter::post( $map[ $sid ] ) : ( 'comment' === $type ? LivePull_Exporter::comment( $map[ $sid ] ) : LivePull_Exporter::term( $map[ $sid ] ) );
		if ( ! $item ) {
			return new WP_Error( 'livepull_excluded', 'This object type is not synced.', array( 'status' => 404 ) );
		}
		return self::with_last_change( array( $item ), $r )[0];
	}
}
