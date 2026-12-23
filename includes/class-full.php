<?php
defined( 'ABSPATH' ) || exit;

// LivePull's job is moving content between databases, so it reads and writes tables directly
// (always through $wpdb with prepared values). Results are never cached on purpose: each read
// must see the database as it is right now.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Search-replace inside values that may be PHP-serialized (any depth, including serialized
 * strings inside serialized data), recalculating string lengths so nothing gets corrupted.
 * Never unserializes, so no plugin classes are needed and nothing is executed.
 */
final class LivePull_Serial {

	public static function replace( $value, array $from, array $to ) {
		if ( ! is_string( $value ) || '' === $value || ! $from ) {
			return $value;
		}
		if ( is_serialized( $value ) ) {
			$p   = 0;
			$out = '';
			if ( self::walk( $value, $p, $out, $from, $to ) && strlen( $value ) === $p ) {
				return $out;
			}
			return $value; // Unparseable serialized data: leave it alone rather than corrupt it.
		}
		return self::text( $value, $from, $to );
	}

	/**
	 * Replace URLs/paths in plain text, only where each one ends: "https://site.co" changes in
	 * "https://site.co/page" or "https://site.co" but not in "https://site.co.uk" or
	 * "https://site.co:8080". One pass, longest match first, so nothing is replaced twice.
	 */
	public static function text( $value, array $from, array $to ) {
		if ( ! is_string( $value ) || '' === $value || ! $from ) {
			return $value;
		}
		static $cache = array();
		$key = md5( implode( "\0", $from ) );
		if ( ! isset( $cache[ $key ] ) ) {
			$sorted = $from;
			usort( $sorted, function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			} );
			$cache[ $key ] = '~(' . implode( '|', array_map( function ( $f ) {
				return preg_quote( $f, '~' );
			}, $sorted ) ) . ')(?![A-Za-z0-9_-]|\.[A-Za-z0-9]|:\d)~';
		}
		$map = array_combine( $from, $to );
		$out = preg_replace_callback( $cache[ $key ], function ( $m ) use ( $map ) {
			return $map[ $m[1] ];
		}, $value );
		return null === $out ? $value : $out;
	}

	private static function walk( $s, &$p, &$out, $from, $to ) {
		$t = isset( $s[ $p ] ) ? $s[ $p ] : '';
		switch ( $t ) {
			case 'N':
				if ( 'N;' !== substr( $s, $p, 2 ) ) {
					return false;
				}
				$out .= 'N;';
				$p   += 2;
				return true;
			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$end = strpos( $s, ';', $p );
				if ( false === $end ) {
					return false;
				}
				$out .= substr( $s, $p, $end - $p + 1 );
				$p    = $end + 1;
				return true;
			case 's':
				if ( ! preg_match( '/\Gs:(\d+):"/', $s, $m, 0, $p ) ) {
					return false;
				}
				$len   = (int) $m[1];
				$start = $p + strlen( $m[0] );
				if ( '";' !== substr( $s, $start + $len, 2 ) ) {
					return false;
				}
				$new  = self::replace( substr( $s, $start, $len ), $from, $to );
				$out .= 's:' . strlen( $new ) . ':"' . $new . '";';
				$p    = $start + $len + 2;
				return true;
			case 'a':
			case 'O':
				$re = 'a' === $t ? '/\Ga:(\d+):\{/' : '/\GO:\d+:"[^"]*":(\d+):\{/';
				if ( ! preg_match( $re, $s, $m, 0, $p ) ) {
					return false;
				}
				$out .= $m[0];
				$p   += strlen( $m[0] );
				for ( $i = 0, $n = (int) $m[1] * 2; $i < $n; $i++ ) {
					if ( ! self::walk( $s, $p, $out, $from, $to ) ) {
						return false;
					}
				}
				if ( '}' !== ( isset( $s[ $p ] ) ? $s[ $p ] : '' ) ) {
					return false;
				}
				$out .= '}';
				$p++;
				return true;
			case 'C': // Custom-serialized object: opaque payload, copied as-is.
				if ( ! preg_match( '/\GC:\d+:"[^"]*":(\d+):\{/', $s, $m, 0, $p ) ) {
					return false;
				}
				$total = strlen( $m[0] ) + (int) $m[1] + 1;
				$out  .= substr( $s, $p, $total );
				$p    += $total;
				return true;
		}
		return false;
	}
}

/**
 * "Copy everything from live": a full copy of live's database and uploads into this site.
 *
 * Live side: read-only endpoints listing tables, rows and upload files (key-protected,
 * can be switched off on live's LivePull screen).
 *
 * Local side: a resumable, time-budgeted job.
 *   1. Back up this whole database.
 *   2. Load every live table into temporary tables (URLs, paths and table prefix rewritten).
 *   3. Download missing/changed files from live's uploads folder.
 *   4. Swap the temporary tables in at once, then restore this site's URL, its LivePull
 *      connection and "discourage search engines", and mark the database as a fresh copy.
 * Nothing on this site changes until step 4, so stopping part-way is harmless.
 */
final class LivePull_Full {

	const TMP = 'lpulltmp_';
	const OLD = 'lpullold_';

	/* ============================================================== Live side */

	/**
	 * Full copies hand over the whole database (users, settings, API keys in plugin settings),
	 * so they're off unless an administrator on live has issued a one-hour, one-use grant.
	 * (LIVEPULL_ALLOW_FULL_COPY in wp-config.php still forces them on, without a grant code.)
	 */
	public static function allowed() {
		if ( defined( 'LIVEPULL_ALLOW_FULL_COPY' ) ) {
			return (bool) LIVEPULL_ALLOW_FULL_COPY;
		}
		$v = self::grant_state();
		return $v && (int) $v['expires'] > time() && empty( $v['used'] );
	}

	/** 'off' | 'always' (wp-config only) | seconds left on the current grant. */
	public static function permission() {
		if ( defined( 'LIVEPULL_ALLOW_FULL_COPY' ) ) {
			return LIVEPULL_ALLOW_FULL_COPY ? 'always' : 'off';
		}
		$v = self::grant_state();
		if ( ! $v || (int) $v['expires'] <= time() || ! empty( $v['used'] ) ) {
			return 'off';
		}
		return (int) $v['expires'] - time();
	}

	/**
	 * Issue a new one-hour, one-use grant and return the code to paste on the local site.
	 * Any earlier grant stops working.
	 *
	 * @return string
	 */
	public static function grant() {
		$token = wp_generate_password( 40, false );
		update_option(
			'livepull_allow_full_copy',
			array(
				'expires' => time() + HOUR_IN_SECONDS,
				'hash'    => hash( 'sha256', $token ),
				'used'    => false,
				'by'      => get_current_user_id(),
			),
			false
		);
		return $token;
	}

	/** Stop accepting Copy everything (the current grant stops working at once). */
	public static function revoke() {
		update_option( 'livepull_allow_full_copy', 'no', false );
		if ( class_exists( 'LivePull_Plugins' ) ) {
			if ( LivePull_Plugins::files_from_live() ) {
				LivePull_Plugin_Files::revoke(); // "Switch off" stops plugin files too.
			}
		}
	}

	/**
	 * Whether this grant code is the current, unexpired, unused one (or wp-config forces copies on).
	 *
	 * @param string $token The code from live.
	 * @return bool
	 */
	public static function accept_token( $token ) {
		if ( defined( 'LIVEPULL_ALLOW_FULL_COPY' ) && LIVEPULL_ALLOW_FULL_COPY ) {
			return true;
		}
		$v     = self::grant_state();
		$token = preg_replace( '/\s+/', '', (string) $token );
		return $v
			&& empty( $v['used'] )
			&& (int) $v['expires'] > time()
			&& '' !== $token
			&& hash_equals( (string) $v['hash'], hash( 'sha256', $token ) );
	}

	/** Mark the current grant as used so it cannot export the database again. */
	public static function consume() {
		$v = self::grant_state();
		if ( ! $v ) {
			return;
		}
		$v['used'] = true;
		update_option( 'livepull_allow_full_copy', $v, false );
	}

	/**
	 * Record that a copy finished, so History on live shows it, and this grant cannot be reused.
	 *
	 * @param WP_REST_Request $r Incoming request (for the source site header).
	 * @return array
	 */
	public static function rest_done( WP_REST_Request $r ) {
		if ( ! self::allowed() || ! self::accept_token( (string) $r->get_header( 'x-livepull-full-copy' ) ) ) {
			return new WP_Error( 'livepull_full_token', 'That grant code is not valid (it may have expired or already been used).', array( 'status' => 403 ) );
		}
		self::consume();
		$site = (string) $r->get_header( 'X-LivePull-Site' );
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip   = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
		$note = $site ? ( 'Site ' . $site ) : 'A connected site';
		if ( $ip ) {
			$note .= ' from ' . $ip;
		}
		LivePull_History::add(
			'full-out',
			array(),
			array(
				'source' => 'copy',
				'note'   => $note . ' copied this site\'s database and uploads.',
			)
		);
		return array( 'ok' => true );
	}

	/* ------------------------------------------- One-click approval (1.6.0) */

	/** How long a request waits for an administrator on live to approve it. */
	const REQUEST_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * A connected site asks for plugin files (Plugins tab). Nothing is allowed yet: an administrator
	 * on live has to approve it on the LivePull screen (the returned link). Only one request waits at
	 * a time. Copy everything doesn't use this: it needs a grant code made on live.
	 *
	 * @param WP_REST_Request $r Incoming request (connection key already checked).
	 * @return array|WP_Error
	 */
	public static function rest_request( WP_REST_Request $r ) {
		$purpose = 'plugins';
		if ( 'plugins' !== (string) $r['purpose'] ) {
			return new WP_Error( 'livepull_full_request', 'Copy everything needs a grant code: on live, open LivePull and click "Allow for 1 hour" under "Copy everything from this site", then paste the code on your local site.', array( 'status' => 400 ) );
		}
		if ( ! LivePull_Plugins::files_from_live() || ! LivePull_Plugin_Files::allowed() ) {
			return new WP_Error( 'livepull_plugin_files_off', 'Live can\'t send plugin files (switched off with LIVEPULL_ALLOW_PLUGIN_FILES in its wp-config.php, or it\'s the WordPress.org version of LivePull).', array( 'status' => 403 ) );
		}
		$id   = wp_generate_password( 32, false );
		$site = esc_url_raw( substr( (string) $r['site'], 0, 200 ) );
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		update_option(
			'livepull_full_copy_request',
			array(
				'hash'    => hash( 'sha256', $id ),
				'site'    => $site,
				'ip'      => filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '',
				'expires' => time() + self::REQUEST_TTL,
				'state'   => 'waiting',
				'purpose' => $purpose,
			),
			false
		);
		return array(
			'id'          => $id,
			'approve_url' => add_query_arg( array( 'page' => 'livepull', 'livepull_approve' => $id ), admin_url( 'admin.php' ) ),
			'expires_in'  => self::REQUEST_TTL,
		);
	}

	/**
	 * The asking site checks whether its request was approved. Once approved, it gets a fresh
	 * one-hour, one-use grant code, once; the request is then finished.
	 *
	 * @param WP_REST_Request $r Incoming request (connection key already checked).
	 * @return array
	 */
	public static function rest_request_status( WP_REST_Request $r ) {
		$q = self::pending_request( (string) $r['id'] );
		if ( ! $q ) {
			return array( 'state' => 'gone' );
		}
		if ( (int) $q['expires'] <= time() ) { // Checked first: an approval can't be collected late.
			delete_option( 'livepull_full_copy_request' );
			return array( 'state' => 'expired' );
		}
		if ( 'declined' === $q['state'] ) {
			delete_option( 'livepull_full_copy_request' );
			return array( 'state' => 'declined' );
		}
		if ( 'approved' === $q['state'] ) {
			delete_option( 'livepull_full_copy_request' );
			// Only ever plugin files (never a full copy, which needs a grant code made on live).
			if ( empty( $q['purpose'] ) || 'plugins' !== $q['purpose'] || ! LivePull_Plugins::files_from_live() ) {
				return array( 'state' => 'gone' );
			}
			return array( 'state' => 'approved', 'grant' => LivePull_Plugin_Files::grant() );
		}
		return array( 'state' => 'waiting', 'expires_in' => (int) $q['expires'] - time() );
	}

	/**
	 * The waiting request with this ID, if any (the ID is checked against its stored hash).
	 *
	 * @param string $id Request ID from the asking site or the approval link.
	 * @return array|null
	 */
	public static function pending_request( $id ) {
		$q  = get_option( 'livepull_full_copy_request' );
		$id = preg_replace( '/[^A-Za-z0-9]/', '', (string) $id );
		if ( ! is_array( $q ) || empty( $q['hash'] ) || '' === $id || ! hash_equals( (string) $q['hash'], hash( 'sha256', $id ) ) ) {
			return null;
		}
		return $q;
	}

	/**
	 * An administrator on live approves or declines the waiting request (caller checks capability
	 * and nonce). Approval only lets the asking site collect one grant code, once.
	 *
	 * @param string $id      Request ID from the approval link.
	 * @param bool   $approve True to approve, false to decline.
	 * @return bool Whether the request was still waiting.
	 */
	public static function decide_request( $id, $approve ) {
		$q = self::pending_request( $id );
		if ( ! $q || 'waiting' !== $q['state'] || (int) $q['expires'] <= time() ) {
			return false;
		}
		$q['state']   = $approve ? 'approved' : 'declined';
		$q['by']      = get_current_user_id();
		$q['expires'] = min( (int) $q['expires'], time() + 5 * MINUTE_IN_SECONDS ); // The asking site collects it within minutes, or not at all.
		update_option( 'livepull_full_copy_request', $q, false );
		if ( $approve ) {
			LivePull_History::add(
				'full-out',
				array(),
				array(
					'source' => 'copy',
					'note'   => sprintf( 'Sending plugin files approved for %s.', $q['site'] ? $q['site'] : 'a connected site' ),
				)
			);
		}
		return true;
	}

	/**
	 * The current grant, or null if none has been issued (legacy "always"/timestamp values do not count).
	 *
	 * @return array|null
	 */
	private static function grant_state() {
		$v = get_option( 'livepull_allow_full_copy', 'no' );
		return ( is_array( $v ) && ! empty( $v['hash'] ) && ! empty( $v['expires'] ) ) ? $v : null;
	}

	/** Table names (without prefix) that are never worth copying (logs, sessions, caches). */
	private static function skipped_tables() {
		return apply_filters( 'livepull_full_copy_skip_tables', array(
			'woocommerce_sessions', 'actionscheduler_logs', 'redirection_404', 'redirection_logs',
			'wfhits', 'wflogins', 'wflivetraffichuman', 'wfblockediplog', 'wfcrawlers', 'wffilechanges', 'wfnotifications',
			'wfstatus', 'wftrafficrates', 'wfknownfilelist', 'wffilemods', 'wfsnipcache', 'wfreversecache',
			'wsal_occurrences', 'wsal_metadata', 'simple_history', 'simple_history_contexts', 'litespeed_url', 'litespeed_url_file',
		) );
	}

	/*
	 * One site of a multisite network: only its own tables, uploads and people are copied. The
	 * users tables are shared by the whole network, so they're narrowed down to this site's people.
	 */

	/**
	 * The full name of a table that belongs in a copy of this site, or '' if it doesn't (another
	 * site's table, or one that belongs to the network as a whole).
	 *
	 * @param string $name Table name without this site's prefix.
	 * @return string
	 */
	private static function site_table( $name ) {
		global $wpdb;
		if ( is_multisite() ) {
			if ( self::is_shared_users( $name ) ) {
				return $wpdb->$name;
			}
			if ( $wpdb->prefix === $wpdb->base_prefix && ( preg_match( '/^\d+_/', $name ) || in_array( $name, array_merge( $wpdb->ms_global_tables, array( 'sitecategories' ) ), true ) ) ) {
				return '';
			}
		}
		return $wpdb->prefix . $name;
	}

	/** Whether this is a users table that every site on this network shares. */
	private static function is_shared_users( $name ) {
		return is_multisite() && in_array( $name, array( 'users', 'usermeta' ), true );
	}

	/**
	 * Network administrators who need an administrator role in the copy, because they have none on
	 * this site itself: whoever made the grant code, or all of them if this site has no
	 * administrator of its own. Otherwise nobody could log in to the copy.
	 *
	 * @return int[]
	 */
	private static function network_admins_needed() {
		static $ids = array();
		$blog = get_current_blog_id();
		if ( ! isset( $ids[ $blog ] ) ) {
			$grant = self::grant_state();
			$by    = $grant && ! empty( $grant['by'] ) ? (int) $grant['by'] : 0;
			$own   = array_map( 'intval', get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) ) );
			$need  = array();
			if ( $by && is_super_admin( $by ) ) {
				$need = array( $by );
			} elseif ( ! $own ) {
				foreach ( get_super_admins() as $login ) {
					$u = get_user_by( 'login', $login );
					if ( $u ) {
						$need[] = (int) $u->ID;
					}
				}
			}
			$ids[ $blog ] = array_values( array_diff( $need, $own ) );
		}
		return $ids[ $blog ];
	}

	/**
	 * Which rows of the shared users table (as "u") are this site's people, as SQL: everyone with
	 * a role here, everyone whose name is on its content, and any network administrator the copy
	 * needs. Checked person by person with the tables' own indexes, so big networks stay quick.
	 *
	 * @return string
	 */
	private static function site_people_sql() {
		global $wpdb;
		$sql = $wpdb->prepare( 'EXISTS ( SELECT 1 FROM %i m WHERE m.user_id = u.ID AND m.meta_key = %s )', $wpdb->usermeta, $wpdb->prefix . 'capabilities' )
			. $wpdb->prepare( ' OR EXISTS ( SELECT 1 FROM %i p WHERE p.post_author = u.ID AND p.post_type <> %s )', $wpdb->posts, 'revision' );
		foreach ( self::network_admins_needed() as $id ) {
			$sql .= $wpdb->prepare( ' OR u.ID = %d', $id );
		}
		return '( ' . $sql . ' )';
	}

	/** How many rows of a shared users table belong to this site (for the progress bar). */
	private static function count_site_people( $name ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- every part is prepared.
		if ( 'users' === $name ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i u WHERE ', $wpdb->users ) . self::site_people_sql() );
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i um INNER JOIN %i u ON u.ID = um.user_id WHERE ', $wpdb->usermeta, $wpdb->users ) . self::site_people_sql() );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Whether someone's whole account goes with the copy (so they can log in to it), or only their
	 * name. Only the name for people with no role on this site, and for network administrators other
	 * than the one who made the grant code: a site's own administrator can make a code, and must
	 * never get a network administrator's login that way.
	 */
	private static function sends_account( $user ) {
		global $wpdb;
		if ( is_super_admin( $user ) ) {
			$grant = self::grant_state();
			return ( defined( 'LIVEPULL_ALLOW_FULL_COPY' ) && LIVEPULL_ALLOW_FULL_COPY ) || ( $grant && ! empty( $grant['by'] ) && (int) $grant['by'] === (int) $user );
		}
		return metadata_exists( 'user', $user, $wpdb->prefix . 'capabilities' );
	}

	/** Whether one of a person's settings goes with the copy. */
	private static function sends_user_setting( $key, $account ) {
		global $wpdb;
		// Logged-in sessions and app passwords work on the whole network; the others say which site is theirs.
		if ( in_array( $key, array( 'session_tokens', '_application_passwords', 'primary_blog', 'source_domain' ), true ) ) {
			return false;
		}
		if ( ! $account ) {
			return in_array( $key, array( 'nickname', 'first_name', 'last_name', 'description', $wpdb->prefix . 'capabilities', $wpdb->prefix . 'user_level' ), true );
		}
		if ( $wpdb->prefix === $wpdb->base_prefix ) {
			return ! preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '\d+_/', $key ); // Another site's.
		}
		return 0 !== strpos( $key, $wpdb->base_prefix ) || 0 === strpos( $key, $wpdb->prefix );
	}

	/**
	 * One page of a shared users table: only this site's people. Both tables page by person (the
	 * cursor is the last user ID sent), so someone's settings are never split over two pages.
	 *
	 * @param string $name   'users' or 'usermeta'.
	 * @param int    $cursor Last user ID already sent.
	 * @param int    $limit  Rows wanted.
	 * @return array Same shape as rest_rows().
	 */
	private static function people_rows( $name, $cursor, $limit ) {
		global $wpdb;
		$cap    = $wpdb->prefix . 'capabilities';
		$admins = self::network_admins_needed();
		$most   = 'users' === $name ? $limit : min( 200, $limit );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- every part is prepared.
		$people = $wpdb->get_results(
			$wpdb->prepare( 'SELECT u.* FROM %i u WHERE u.ID > %d AND ', $wpdb->users, $cursor ) . self::site_people_sql() . $wpdb->prepare( ' ORDER BY u.ID ASC LIMIT %d', $most ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( $wpdb->last_error ) {
			return new WP_Error( 'livepull_people', 'Live could not read the list of this site\'s users.', array( 'status' => 500 ) );
		}
		update_meta_cache( 'user', wp_list_pluck( $people, 'ID' ) );
		$top   = 'usermeta' === $name && $admins ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(umeta_id) FROM %i', $wpdb->usermeta ) ) : 0;
		$out   = array();
		$bytes = 0;
		$sent  = 0;
		foreach ( $people as $u ) {
			$id      = (int) $u['ID'];
			$account = self::sends_account( $id );
			$admin   = in_array( $id, $admins, true );
			$rows    = array();
			if ( 'users' === $name ) {
				unset( $u['spam'], $u['deleted'] ); // Only networks have these columns.
				if ( ! $account ) {
					$u['user_pass']           = '';
					$u['user_activation_key'] = '';
					$u['user_email']          = '';
				}
				$rows[] = $u;
			} else {
				$has_role = false;
				foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY umeta_id ASC', $wpdb->usermeta, $id ), ARRAY_A ) as $m ) {
					if ( ! self::sends_user_setting( (string) $m['meta_key'], $account ) ) {
						continue;
					}
					if ( $cap === $m['meta_key'] ) {
						$has_role = true;
						if ( $admin ) {
							$m['meta_value'] = serialize( array( 'administrator' => true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- WordPress's own format for roles; not a query.
						}
					}
					$rows[] = $m;
				}
				if ( $admin && ! $has_role ) {
					$rows[] = array(
						'umeta_id'   => (string) ( $top + 1 + (int) array_search( $id, $admins, true ) ), // Not used by any other row.
						'user_id'    => (string) $id,
						'meta_key'   => $cap, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a row being sent, not a query.
						'meta_value' => serialize( array( 'administrator' => true ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
					);
				}
			}
			foreach ( $rows as $row ) {
				list( $enc, $size ) = self::encode_row( $row );
				$out[]  = $enc;
				$bytes += $size;
			}
			$cursor = $id;
			$sent++;
			if ( $bytes > 2 * MB_IN_BYTES || count( $out ) >= $limit ) {
				break;
			}
		}
		return array(
			'rows'   => $out,
			'cursor' => (string) $cursor,
			'done'   => count( $people ) < $most && $sent === count( $people ),
		);
	}

	/** A row ready to send as JSON, and roughly how big it is. @return array{0:array,1:int} */
	private static function encode_row( array $row ) {
		$enc   = array();
		$bytes = 0;
		foreach ( $row as $col => $v ) {
			if ( null !== $v && ! preg_match( '//u', $v ) ) {
				$v = array( 'b64' => base64_encode( $v ) ); // phpcs:ignore -- binary-safe transport.
			}
			$enc[ $col ] = $v;
			$bytes      += is_string( $v ) ? strlen( $v ) : 64;
		}
		return array( $enc, $bytes );
	}

	public static function rest_tables() {
		global $wpdb;
		$like   = $wpdb->esc_like( $wpdb->prefix ) . '%';
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
		$skip   = self::skipped_tables();
		$out    = array();
		if ( is_multisite() ) {
			$tables = array_unique( array_merge( $tables, array( $wpdb->users, $wpdb->usermeta ) ) ); // Named without this site's own prefix.
		}
		foreach ( $tables as $full ) {
			$name = substr( $full, strlen( $wpdb->prefix ) );
			if ( is_multisite() && in_array( $full, array( $wpdb->users, $wpdb->usermeta ), true ) ) {
				$name = $wpdb->users === $full ? 'users' : 'usermeta';
			}
			if ( in_array( $name, $skip, true ) || 0 === strpos( $name, self::TMP ) || 0 === strpos( $name, self::OLD ) ) {
				continue;
			}
			if ( self::site_table( $name ) !== $full ) {
				continue; // Another site's table, or the network's own.
			}
			$kind = $wpdb->get_row( $wpdb->prepare( 'SHOW FULL TABLES WHERE %i = %s', 'Tables_in_' . DB_NAME, $full ), ARRAY_N );
			if ( $kind && isset( $kind[1] ) && 'BASE TABLE' !== $kind[1] ) {
				continue; // Views etc.
			}
			$schema = LivePull_Schema::describe( $full );
			if ( is_wp_error( $schema ) ) {
				continue;
			}
			if ( self::is_shared_users( $name ) ) {
				$schema['columns'] = array_values( array_filter( $schema['columns'], function ( $c ) use ( $name ) {
					return 'users' !== $name || ! in_array( $c['name'], array( 'spam', 'deleted' ), true ); // Only networks have these.
				} ) );
				$rows = self::count_site_people( $name );
			} else {
				$rows = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $full ) );
			}
			$out[] = array(
				'name'   => $name,
				'schema' => $schema,
				'rows'   => (int) $rows,
				'pk'     => LivePull_Schema::primary_key( $schema ),
			);
		}
		return array( 'prefix' => $wpdb->prefix, 'tables' => $out );
	}

	/**
	 * Rows of one table. Single-column numeric primary keys page by key (fast on big
	 * tables); others page by offset. Stops at ~2 MB so responses stay small.
	 */
	public static function rest_rows( WP_REST_Request $r ) {
		global $wpdb;
		$name  = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $r['table'] );
		$full  = self::site_table( $name );
		$limit = max( 1, min( 2000, (int) $r['limit'] ) );
		if ( '' === $name || '' === $full || $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $full ) ) ) !== $full ) {
			return new WP_Error( 'livepull_no_table', 'Unknown table.', array( 'status' => 404 ) );
		}
		if ( self::is_shared_users( $name ) ) {
			return self::people_rows( $name, (int) $r['cursor'], $limit );
		}
		$pk     = (string) $r['pk'];
		$cursor = (string) $r['cursor'];
		$keyset = '' !== $pk && preg_match( '/^[A-Za-z0-9_]+$/', $pk );
		if ( $keyset ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE %i > %s ORDER BY %i ASC LIMIT %d', $full, $pk, '' === $cursor ? '-1' : $cursor, $pk, $limit ),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i LIMIT %d, %d', $full, (int) $cursor, $limit ), ARRAY_A );
		}
		$out      = array();
		$bytes    = 0;
		$last     = null;
		$consumed = 0;
		foreach ( $rows as $row ) {
			$consumed++;
			// Logged-in sessions stay on live: copying them would let a copy of the database
			// be used to hijack live logins.
			if ( 'usermeta' === $name && isset( $row['meta_key'] ) && 'session_tokens' === $row['meta_key'] ) {
				$last = $row;
				continue;
			}
			// Live's site activity (logins, settings, users) stays on live.
			if ( 'livepull_log' === $name && isset( $row['source'] ) && 'event' === $row['source'] ) {
				$last = $row;
				continue;
			}
			list( $enc, $size ) = self::encode_row( $row );
			$bytes += $size;
			$out[]  = $enc;
			$last   = $row;
			if ( $bytes > 2 * MB_IN_BYTES ) {
				break;
			}
		}
		$next     = $keyset ? ( $last ? (string) $last[ $pk ] : $cursor ) : (string) ( (int) $cursor + $consumed );
		return array(
			'rows'   => $out,
			'cursor' => $next,
			'done'   => count( $rows ) < $limit && $consumed === count( $rows ),
		);
	}

	/** Folders inside uploads that are caches or backups, not content. */
	private static function skipped_dirs() {
		return apply_filters( 'livepull_full_copy_skip_dirs', array( 'et-cache', 'cache', 'elementor/css', 'livepull-backups', 'backup', 'backups', 'ai1wm-backups', 'updraft', 'wp-staging', 'bb-plugin/cache', 'wc-logs', 'wpforms/cache', 'litespeed', 'sucuri', 'wflogs' ) );
	}

	public static function rest_files( WP_REST_Request $r ) {
		$uploads = wp_get_upload_dir();
		$base    = wp_normalize_path( untrailingslashit( $uploads['basedir'] ) );
		$offset  = max( 0, (int) $r['offset'] );
		$limit   = max( 1, min( 5000, (int) $r['limit'] ) );
		if ( ! is_dir( $base ) ) {
			return array( 'files' => array(), 'next' => $offset, 'done' => true, 'baseurl' => $uploads['baseurl'] );
		}
		// The listing is written to a temporary file on the first page and read page by page
		// after that, so even a huge media library never has to fit in memory.
		// Each copy has its own listing (named by the token it sends), so two copies at once
		// never share one, and a listing is never rebuilt part-way (that could change its order).
		$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $r['token'] );
		$lists = LivePull_Config::work_dir( 'lists' );
		$index = $lists . '/files-' . md5( $base . '|' . LivePull_Config::secret() . '|' . $token ) . '.txt';
		if ( 0 === $offset ) {
			foreach ( (array) glob( $lists . '/files-*' ) as $old ) {
				if ( filemtime( $old ) < time() - DAY_IN_SECONDS ) {
					wp_delete_file( $old ); // Listings from copies that never finished.
				}
			}
			$total = self::write_file_index( $base, $index );
			if ( is_wp_error( $total ) ) {
				return $total;
			}
		} elseif ( ! is_readable( $index ) ) {
			return new WP_Error( 'livepull_listing_gone', 'The list of uploads on live has expired. Start the listing again.', array( 'status' => 410 ) );
		}
		// Plain line-by-line reading (SplFileObject::seek() returns the wrong line before PHP 8.0.1).
		$fh = fopen( $index, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return new WP_Error( 'livepull_listing_gone', 'The list of uploads on live could not be read. Start the listing again.', array( 'status' => 410 ) );
		}
		$total = (int) trim( (string) fgets( $fh ) ); // Then: how many files.
		for ( $i = 0; $i < $offset && false !== fgets( $fh ); $i++ ) {
			// Skip to this page.
		}
		$files = array();
		while ( count( $files ) < $limit ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				break;
			}
			$rel = rtrim( $line, "\n" );
			if ( '' === $rel ) {
				continue;
			}
			$files[] = array(
				'path' => $rel,
				'size' => (int) @filesize( $base . '/' . $rel ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- deleted since listing: size 0.
				'url'  => $uploads['baseurl'] . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $rel ) ) ),
			);
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$next = $offset + count( $files );
		$done = $next >= $total || ! $files; // An empty page always ends the listing.
		if ( $done ) {
			wp_delete_file( $index );
		}
		return array( 'files' => $files, 'next' => $next, 'done' => $done, 'total' => $total );
	}

	/** Write every uploads file path (one per line, count first) to $index. @return int|WP_Error */
	private static function write_file_index( $base, $index ) {
		$skip = self::skipped_dirs();
		$tmp  = $index . '.part';
		$out  = fopen( $tmp, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $out ) {
			return new WP_Error( 'livepull_files', 'Could not write a temporary file listing on live.', array( 'status' => 500 ) );
		}
		$count = 0;
		// A network's main site: the other sites' uploads are in folders inside its own.
		$sites = is_multisite() && is_main_site();
		$dirs  = new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS );
		if ( $sites ) {
			$dirs = new RecursiveCallbackFilterIterator( $dirs, function ( $f ) use ( $base ) {
				return ! preg_match( '#^/sites/\d+$#', substr( wp_normalize_path( $f->getPathname() ), strlen( $base ) ) );
			} );
		}
		$it = new RecursiveIteratorIterator( $dirs );
		foreach ( $it as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$rel = ltrim( substr( wp_normalize_path( $file->getPathname() ), strlen( $base ) ), '/' );
			if ( LivePull_Config::is_work_path( $rel ) ) {
				continue; // LivePull's own folder (backups, lists, staging) never travels.
			}
			foreach ( $skip as $d ) {
				if ( 0 === strpos( $rel, $d . '/' ) ) {
					continue 2;
				}
			}
			if ( preg_match( '/\.(log|php\d?|phtml|phar|sql)(\.gz)?$/i', $rel ) || false !== strpos( $rel, "\n" ) ) {
				continue; // Never list code, logs or database dumps.
			}
			$line = $rel . "\n";
			if ( strlen( $line ) !== (int) fwrite( $out, $line ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				wp_delete_file( $tmp );
				return self::listing_error();
			}
			$count++;
		}
		if ( ! fclose( $out ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			wp_delete_file( $tmp );
			return self::listing_error();
		}
		// Count goes first: write it, then the list. Every step is checked, and a listing that
		// can't be written completely is deleted, so a short list is never mistaken for a whole one.
		$final = fopen( $index, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$in    = fopen( $tmp, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$head  = $count . "\n";
		$ok    = $final && $in && strlen( $head ) === (int) fwrite( $final, $head ) && false !== stream_copy_to_stream( $in, $final ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		if ( $in ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( $final && ! fclose( $final ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$ok = false;
		}
		$expect = strlen( $head ) + (int) filesize( $tmp );
		wp_delete_file( $tmp );
		if ( ! $ok || (int) filesize( $index ) !== $expect ) {
			wp_delete_file( $index );
			return self::listing_error();
		}
		return $count;
	}

	private static function listing_error() {
		return new WP_Error( 'livepull_files', 'Could not write the list of uploads on live (is its disk full?).', array( 'status' => 500 ) );
	}

	/* ============================================================= Local side */

	const STATE = 'livepull_full_state';

	/** Settings that say where uploads are kept. */
	const UPLOAD_PLACE = array( 'upload_path', 'upload_url_path' );

	private static function client() {
		$c = LivePull_Puller::client();
		$g = get_option( 'livepull_full_copy_grant', '' );
		if ( is_string( $g ) && '' !== $g && method_exists( $c, 'with_full_grant' ) ) {
			$c->with_full_grant( $g );
		}
		return $c;
	}

	/** @return array|WP_Error state */
	public static function start( array $opts ) {
		global $wpdb;
		$opts    = wp_parse_args( $opts, array( 'files' => true, 'backup' => true, 'keep_local' => true ) );
		$notices = array();
		$remote  = LivePull_Puller::connect( $notices, true );
		if ( is_wp_error( $remote ) ) {
			return $remote;
		}
		if ( empty( $remote['full_copy'] ) ) {
			return new WP_Error( 'livepull_full_off', 'Live needs to allow this copy first (it shares the whole database). 1) Open LivePull on live. 2) Under "Copy everything from this site", click "Allow for 1 hour". 3) Click Copy next to the grant code. 4) Paste it into "Grant code from live" here and try again. A code works for one copy, within the hour, so a used or expired code needs a new one. Nothing on this site was changed.' );
		}
		$list = self::client()->get( 'db-tables' );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		if ( ! self::resume_placing( 0 ) ) {
			return new WP_Error( 'livepull_placing', 'Files from the last copy are still being moved into place. Try again in a moment.' );
		}
		$lock = LivePull_Puller::lock_acquire( 'copy' );
		if ( '' === $lock ) {
			return new WP_Error( 'livepull_locked', 'A pull is running. Wait for it to finish, or cancel it.' );
		}
		self::clear_cancel();
		self::drop_temp_tables();
		self::remove_stages();

		// Settings that belong to THIS site and must survive the copy.
		$keep = array();
		$own  = array( 'siteurl', 'home', 'blog_public', 'livepull_block_tracking', 'livepull_hold_email', 'livepull_held_emails', 'livepull_copy_home', 'livepull_remote', 'livepull_remote_secret', 'livepull_secret', 'livepull_remote_url_style', 'livepull_history', 'livepull_schedule', 'livepull_groups', 'livepull_role', 'livepull_backup_suffix', 'livepull_push_remote', 'livepull_push_undone_since', 'livepull_push', 'livepull_pushes', 'livepull_full_copy_grant', 'livepull_stats_on', 'livepull_stats_id', 'livepull_stats_asked', 'livepull_stats_last' );
		if ( ! empty( $remote['network'] ) ) {
			$own = array_merge( $own, self::UPLOAD_PLACE ); // On a network these can point at the site's folder there.
		}
		foreach ( $own as $o ) {
			$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $o ) );
			if ( null !== $v ) {
				$keep[ $o ] = $v;
			}
		}

		// Your local edits since the last pull: saved now, put back after the copy.
		$kept = $opts['keep_local'] ? self::save_local_edits() : array( 'file' => '', 'count' => 0 );
		if ( is_wp_error( $kept ) ) {
			LivePull_Puller::lock_release( $lock );
			return $kept;
		}
		if ( $kept['count'] ) {
			$notices[] = sprintf( 'Your %d local change(s) since the last pull will be kept and put back after the copy.', $kept['count'] );
		}

		$tables = array();
		foreach ( $list['tables'] as $t ) {
			$t['done_rows'] = 0;
			$tables[]       = $t;
		}

		return array(
			'lock'     => $lock,
			'remote'   => $remote,
			'rprefix'  => $list['prefix'],
			'tables'   => $tables,
			'ti'       => 0,
			'cursor'   => '',
			'created'  => false,
			'keep'     => $keep,
			'kept'     => $kept,
			'cursor0'  => (int) get_option( 'livepull_cursor', 0 ),
			'opts'     => $opts,
			'phase'    => $opts['backup'] ? 'backup' : 'tables',
			'files_offset' => 0,
			'files_total'  => 0,
			'files_done'   => 0,
			'files_got'    => 0,
			'queue'        => array(),
			// Downloaded files wait here until the database has switched over, so cancelling
			// or a failure leaves this site's uploads untouched too.
			'stage'        => self::stage_dir(),
			'staged'       => 0,
			'rows_total'   => array_sum( wp_list_pluck( $tables, 'rows' ) ),
			'rows_done'    => 0,
			'errors'       => array(),
			'backup_file'  => '',
			'activity'     => 'Starting…',
			'done'         => false,
			'notices'      => $notices,
			'pairs'        => self::replacement_pairs( $remote ),
		);
	}

	/** One address on live → the same one here, however it's written (https, http or neither). */
	private static function address_pairs( $live, $local ) {
		$host  = preg_replace( '#^https?://#', '', untrailingslashit( $live ) );
		$local = untrailingslashit( $local );
		$pairs = array();
		foreach ( array( 'https://', 'http://', '//' ) as $scheme ) {
			$pairs[ $scheme . $host ] = '//' === $scheme ? preg_replace( '#^https?:#', '', $local ) : $local;
		}
		return $pairs;
	}

	/** Live URLs and server paths → this site's. Longest first. */
	private static function replacement_pairs( array $remote ) {
		$pairs = array();
		foreach ( array( 'home' => home_url(), 'siteurl' => site_url() ) as $k => $local ) {
			if ( empty( $remote[ $k ] ) ) {
				continue;
			}
			$pairs = array_merge( $pairs, self::address_pairs( $remote[ $k ], $local ) );
		}
		// A site on a network keeps its uploads in a folder of its own (uploads/sites/2), here
		// they go in the normal uploads folder.
		if ( ! empty( $remote['network'] ) && ! empty( $remote['upload_baseurl'] ) ) {
			$pairs = array_merge( $pairs, self::address_pairs( $remote['upload_baseurl'], wp_get_upload_dir()['baseurl'] ) );
		}
		// Server paths stored in settings (cache folders, upload paths): live's → this site's.
		$here = LivePull_Config::paths();
		if ( ! empty( $remote['paths'] ) && is_array( $remote['paths'] ) ) {
			foreach ( $here as $k => $local ) {
				if ( ! empty( $remote['paths'][ $k ] ) && is_string( $remote['paths'][ $k ] ) && untrailingslashit( $remote['paths'][ $k ] ) !== untrailingslashit( $local ) ) {
					$pairs[ untrailingslashit( $remote['paths'][ $k ] ) ] = untrailingslashit( $local );
				}
			}
		}
		$out = array();
		foreach ( $pairs as $f => $t ) {
			if ( $f !== $t ) {
				$out[ $f ] = $t;
				$out[ str_replace( '/', '\/', $f ) ] = str_replace( '/', '\/', $t ); // JSON-escaped.
			}
		}
		uksort( $out, function ( $a, $b ) {
			return strlen( $b ) - strlen( $a );
		} );
		return array( array_keys( $out ), array_values( $out ) );
	}

	/** @return array|WP_Error */
	public static function step( array $state, $budget = 8 ) {
		global $wpdb;
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		$t0  = microtime( true );
		$out = function () use ( $t0, $budget ) {
			return $budget > 0 && ( microtime( true ) - $t0 ) >= $budget;
		};
		$wpdb->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );

		while ( ! $state['done'] ) {
			// Once the database has switched over there's no going back: whatever state this
			// request was handed (even a stale "swap"), carry on moving the files into place.
			if ( 'place' === $state['phase'] || self::placing() ) {
				$state['phase']    = 'place';
				$state['activity'] = sprintf( 'Moving %d downloaded files into the uploads folder…', $state['staged'] );
				// Moves are renames on the same disk, so allow a little longer than a normal step:
				// after the switch the person may be logged out and the next request may not come.
				// If it does run out of time, any admin page load finishes the job (resume_placing()).
				$place_out = function () use ( $t0, $budget ) {
					return $budget > 0 && ( microtime( true ) - $t0 ) >= max( $budget, 20 );
				};
				if ( self::place_files( $state, $place_out ) ) {
					$state['done']     = true;
					$state['activity'] = 'Finished';
					LivePull_Puller::lock_release( isset( $state['lock'] ) ? $state['lock'] : '' );
					LivePull_History::add( 'copy', array( 'errors' => $state['errors'], 'files' => (int) $state['files_got'] ), array( 'backup' => isset( $state['backup_file'] ) ? $state['backup_file'] : '', 'note' => sprintf( '%d tables copied from live', count( $state['tables'] ) ) ) );
				}
				break;
			}
			if ( self::cancelled() ) {
				self::clear_cancel();
				self::abort();
				return new WP_Error( 'livepull_cancelled', 'Cancelled. Nothing on this site was changed.' );
			}
			if ( 'backup' === $state['phase'] ) {
				if ( defined( 'WP_CLI' ) && WP_CLI ) {
					$state['activity'] = 'Backing up this site\'s whole database…';
					$file              = LivePull_Backup::create( true );
					if ( is_wp_error( $file ) ) {
						self::abort();
						return new WP_Error( 'livepull_backup', 'Backup failed, so nothing was changed: ' . $file->get_error_message() );
					}
					$state['backup_file'] = $file;
					$state['phase']       = 'tables';
				} else {
					// In the browser: a few thousand rows per request, so big databases can't time out.
					if ( empty( $state['bk'] ) ) {
						$state['bk'] = LivePull_Backup::chunk_start( true );
					}
					$state['activity'] = sprintf( 'Backing up this site\'s database (table %d of %d)…', min( $state['bk']['ti'] + 1, count( $state['bk']['tables'] ) ), count( $state['bk']['tables'] ) );
					$r = LivePull_Backup::chunk_step( $state['bk'], $out );
					if ( is_wp_error( $r ) ) {
						self::abort();
						return new WP_Error( 'livepull_backup', 'Backup failed, so nothing was changed: ' . $r->get_error_message() );
					}
					if ( true === $r ) {
						$state['backup_file'] = $state['bk']['file'];
						unset( $state['bk'] );
						$state['phase'] = 'tables';
					}
				}
			} elseif ( 'tables' === $state['phase'] ) {
				if ( $state['ti'] >= count( $state['tables'] ) ) {
					$state['phase'] = $state['opts']['files'] ? 'files' : 'swap';
					continue;
				}
				$res = self::copy_table_chunk( $state );
				if ( is_wp_error( $res ) ) {
					self::abort();
					return $res;
				}
				$state = $res;
			} elseif ( 'files' === $state['phase'] ) {
				$res = self::files_chunk( $state, $out );
				if ( is_wp_error( $res ) ) {
					self::abort();
					return $res;
				}
				$state = $res;
			} elseif ( 'swap' === $state['phase'] ) {
				$state['activity'] = 'Switching this site over to the copy…';
				$res = self::swap( $state );
				if ( is_wp_error( $res ) ) {
					self::abort();
					return $res;
				}
				update_option( self::PLACING, $state['stage'], false ); // Already there; just in case live has no options table.
				$state['phase'] = 'place';
				continue;
			}
			if ( $out() ) {
				break;
			}
		}
		// Until the switch-over, stop if the lock was taken away (someone pressed Stop/Unlock,
		// or it was abandoned and another run claimed it). After it, the lock went with the old
		// database and only moving files into place is left.
		if ( ! $state['done'] && in_array( $state['phase'], array( 'backup', 'tables', 'files', 'swap' ), true )
			&& ! LivePull_Puller::lock_renew( isset( $state['lock'] ) ? $state['lock'] : '' ) ) {
			self::abort();
			return new WP_Error( 'livepull_locked', 'Copy everything was stopped because another pull took over. Nothing on this site was changed.' );
		}
		return $state;
	}

	/** Ask a running copy to stop (it checks between tables and right before switching over). */
	public static function request_cancel() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", 'livepull_full_cancel' ) );
		$wpdb->insert( $wpdb->options, array( 'option_name' => 'livepull_full_cancel', 'option_value' => (string) time(), 'autoload' => 'no' ) );
	}

	/** Read straight from the database: the flag is set by a different request. */
	private static function cancelled() {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'livepull_full_cancel' ) );
	}

	private static function clear_cancel() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", 'livepull_full_cancel' ) );
	}

	/** Stop: drop temporary tables and downloaded files. This site is unchanged. */
	public static function abort() {
		self::drop_temp_tables();
		if ( ! self::placing() ) { // Never after the switch: those files belong to the new database.
			self::remove_stages();
		}
		LivePull_Puller::lock_release_source( 'copy' );
	}

	const PLACING = 'livepull_full_placing';

	/** The staging folder still being moved into uploads after a switch-over, or ''. */
	public static function placing() {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::PLACING ) );
		return $v ? (string) $v : '';
	}

	/**
	 * Finish moving files after a copy whose request ended early (time limit, closed tab, logged
	 * out by the switch). Runs on admin page loads and before any new copy. @return bool done.
	 */
	public static function resume_placing( $seconds = 20 ) {
		$stage = self::placing();
		if ( ! $stage ) {
			return true;
		}
		$t0    = microtime( true );
		$state = array( 'stage' => $stage, 'errors' => array() );
		$done  = self::place_files( $state, function () use ( $t0, $seconds ) {
			return $seconds > 0 && ( microtime( true ) - $t0 ) >= $seconds;
		} );
		if ( $state['errors'] ) {
			update_option( 'livepull_full_place_errors', $state['errors'], false );
		}
		return $done;
	}

	/** Access-rule files written into each staging folder (never moved into uploads). */
	const STAGE_GUARDS = array( '.htaccess', 'web.config', 'index.php', 'index.html' );

	/**
	 * A new, unguessable staging folder next to uploads (same disk, so moving is instant), with
	 * the same deny rules as the backups folder.
	 */
	private static function stage_dir() {
		return LivePull_Config::work_dir( 'stage-' . strtolower( wp_generate_password( 24, false ) ) );
	}

	/** Delete abandoned staging folders (never the one still being moved into place). */
	private static function remove_stages() {
		$keep = self::placing();
		foreach ( (array) glob( LivePull_Config::work_dir() . '/stage-*', GLOB_ONLYDIR ) as $dir ) {
			if ( wp_normalize_path( $dir ) !== $keep ) {
				LivePull_Config::fs()->delete( $dir, true );
			}
		}
	}

	/** Where a staged copy of an uploads file goes. */
	private static function staged_path( array $state, $dest ) {
		$uploads = wp_get_upload_dir();
		return $state['stage'] . '/' . ltrim( substr( $dest, strlen( wp_normalize_path( $uploads['basedir'] ) ) ), '/' );
	}

	/**
	 * Move staged files into uploads, resumably: each moved file leaves the staging folder, so
	 * a later call carries on where this one stopped.
	 *
	 * @return bool true when finished (false: out of time, call again).
	 */
	private static function place_files( array &$state, callable $out ) {
		$fs    = LivePull_Config::fs();
		$stage = $state['stage'];
		if ( ! is_dir( $stage ) ) {
			delete_option( self::PLACING );
			return true;
		}
		$uploads = wp_normalize_path( wp_get_upload_dir()['basedir'] );
		$failed  = 0;
		$it      = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $stage, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $out() ) {
				return false;
			}
			if ( ! $file->isFile() ) {
				continue;
			}
			$rel = ltrim( substr( wp_normalize_path( $file->getPathname() ), strlen( $stage ) ), '/' );
			if ( in_array( $rel, self::STAGE_GUARDS, true ) ) {
				continue; // The staging folder's own access rules, not uploads.
			}
			$dest = LivePull_Importer::safe_dest( $rel );
			if ( ! $dest || 0 !== strpos( $dest, $uploads . '/' ) ) {
				continue;
			}
			wp_mkdir_p( dirname( $dest ) );
			if ( ! is_dir( dirname( $dest ) ) || ! $fs->move( $file->getPathname(), $dest, true ) ) {
				$failed++;
				if ( count( $state['errors'] ) < 50 ) {
					$state['errors'][] = 'Could not move ' . $rel . ' into the uploads folder.';
				}
			}
		}
		if ( $failed ) {
			// Keep what couldn't be moved, under a name the clean-up never deletes, and say where.
			$kept = dirname( $stage ) . '/unplaced-' . substr( basename( $stage ), 6 );
			$fs->move( $stage, $kept, false );
			$state['errors'][] = sprintf( '%d file(s) could not be moved into the uploads folder. They are kept in %s: copy them into uploads by hand.', $failed, $kept );
		} else {
			$fs->delete( $stage, true );
		}
		delete_option( self::PLACING );
		return true;
	}

	private static function tmp_name( $name ) {
		global $wpdb;
		return $wpdb->prefix . self::TMP . $name;
	}

	private static function drop_temp_tables() {
		global $wpdb;
		foreach ( array( self::TMP, self::OLD ) as $mark ) {
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $mark ) . '%' ) ) as $t ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t ) );
			}
		}
	}

	private static function copy_table_chunk( array $state ) {
		global $wpdb;
		$t   = $state['tables'][ $state['ti'] ];
		$tmp = self::tmp_name( $t['name'] );
		if ( strlen( $tmp ) > 64 ) {
			$state['errors'][] = 'Skipped table ' . $t['name'] . ' (name too long for a temporary copy).';
			$state['ti']++;
			$state['cursor']  = '';
			$state['created'] = false;
			return $state;
		}

		if ( ! $state['created'] ) {
			if ( empty( $t['schema'] ) || ! is_array( $t['schema'] ) ) {
				return new WP_Error( 'livepull_create', 'Live\'s copy of LivePull is too old for Copy everything. Update LivePull on live, then try again. Nothing here was changed.' );
			}
			$made = LivePull_Schema::create( $tmp, $t['schema'] );
			if ( is_wp_error( $made ) ) {
				return new WP_Error( 'livepull_create', sprintf( 'Could not make a copy of table %s (%s), so nothing was changed.', $t['name'], $made->get_error_message() ) );
			}
			$state['created'] = true;
		}

		$pk     = 1 === count( $t['pk'] ) ? $t['pk'][0] : '';
		$state['activity'] = sprintf( 'Copying table %s (%d of %d)', $t['name'], $state['ti'] + 1, count( $state['tables'] ) );
		$res = self::client()->get( 'db-rows', array( 'table' => $t['name'], 'pk' => $pk, 'cursor' => $state['cursor'], 'limit' => 1000 ) );
		if ( is_wp_error( $res ) && $pk && in_array( (string) $state['cursor'], array( '', '0' ), true ) ) {
			// A key that can't be paged by key (e.g. not a number): page by offset instead. Only
			// on the table's first page, and from an empty copy, so no row is written twice.
			// (A failure later on, e.g. live timing out, is reported and the page is tried again.)
			$t['keys'] = $t['pk']; // Still the copy's primary key, so a repeated page replaces its rows.
			$t['pk']   = array();
			$state['tables'][ $state['ti'] ] = $t;
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $tmp ) );
			$state['tables'][ $state['ti'] ]['done_rows'] = 0;
			$res = self::client()->get( 'db-rows', array( 'table' => $t['name'], 'pk' => '', 'cursor' => '0', 'limit' => 1000 ) );
		}
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'livepull_rows', 'Copying ' . $t['name'] . ' failed: ' . $res->get_error_message() );
		}

		if ( $res['rows'] ) {
			$err = self::insert_rows( $tmp, $t['name'], $res['rows'], $state );
			if ( is_wp_error( $err ) ) {
				return $err;
			}
			$state['rows_done']                         += count( $res['rows'] );
			$state['tables'][ $state['ti'] ]['done_rows'] += count( $res['rows'] );
		}
		$state['cursor'] = (string) $res['cursor'];
		if ( ! empty( $res['done'] ) ) {
			$state['ti']++;
			$state['cursor']  = '';
			$state['created'] = false;
		}
		return $state;
	}

	private static function insert_rows( $tmp, $name, array $rows, array $state ) {
		global $wpdb;
		list( $from, $to ) = $state['pairs'];
		$lp         = $wpdb->prefix;
		$rp         = $state['rprefix'];
		$fix_prefix = ( $lp !== $rp );
		$cols       = array_keys( $rows[0] );
		$out        = array();
		foreach ( $rows as $row ) {
			$vals = array();
			foreach ( $row as $col => $v ) {
				$v = LivePull_Schema::unpack( $v );
				if ( is_string( $v ) ) {
					$v = LivePull_Serial::replace( $v, $from, $to );
				}
				// Table prefix lives inside some keys: wp_user_roles, wp_capabilities, wp_user_level…
				if ( $fix_prefix && is_string( $v ) && 0 === strpos( $v, $rp ) &&
					( ( 'options' === $name && 'option_name' === $col ) || ( 'usermeta' === $name && 'meta_key' === $col ) ) ) {
					$v = $lp . substr( $v, strlen( $rp ) );
				}
				$vals[] = $v;
			}
			$out[] = $vals;
		}
		// A page written again after a timeout (its rows went in, but the request ended before
		// that was noted): those rows are replaced, not an error. Only for tables with a primary
		// key, where a repeat is the same row; any other clash is still reported.
		$t    = $state['tables'][ $state['ti'] ];
		$keys = ! empty( $t['keys'] ) ? $t['keys'] : $t['pk'];
		$ok   = $keys ? LivePull_Schema::forget( $tmp, (array) $keys, $cols, $out ) : true;
		if ( true === $ok ) {
			$ok = LivePull_Schema::insert( $tmp, $cols, $out );
		}
		return is_wp_error( $ok ) ? new WP_Error( 'livepull_insert', 'Writing ' . $name . ' failed: ' . $ok->get_error_message() ) : true;
	}

	private static function files_chunk( array $state, callable $out ) {
		$client = self::client();
		while ( ! $out() ) {
			if ( $state['queue'] ) {
				$f    = array_shift( $state['queue'] );
				$dest = LivePull_Importer::safe_dest( $f['path'] );
				$state['files_done']++;
				$state['activity'] = sprintf( 'Downloading uploads: %d of %d files checked', $state['files_done'], $state['files_total'] );
				if ( ! $dest ) {
					continue;
				}
				if ( file_exists( $dest ) && filesize( $dest ) === (int) $f['size'] ) {
					continue; // Already here.
				}
				$staged = self::staged_path( $state, $dest );
				if ( file_exists( $staged ) && filesize( $staged ) === (int) $f['size'] ) {
					continue; // Already downloaded by this copy.
				}
				$res = $client->download( $f['url'], $staged );
				if ( is_wp_error( $res ) ) {
					if ( count( $state['errors'] ) < 50 ) {
						$state['errors'][] = 'Could not download ' . $f['path'] . ': ' . $res->get_error_message();
					}
				} else {
					$state['files_got']++;
					$state['staged']++;
				}
				continue;
			}
			if ( $state['files_offset'] < 0 ) {
				$state['phase'] = 'swap';
				return $state;
			}
			$state['activity'] = 'Listing live\'s uploads folder…';
			if ( empty( $state['files_token'] ) ) {
				$state['files_token'] = wp_generate_password( 20, false );
			}
			$res = $client->get( 'files', array( 'offset' => $state['files_offset'], 'limit' => 2000, 'token' => $state['files_token'] ) );
			// The client reports live's "list expired" answer as HTTP 410.
			$gone = is_wp_error( $res ) && in_array( $res->get_error_code(), array( 'livepull_listing_gone', 'livepull_http_410' ), true );
			if ( $gone && empty( $state['files_relisted'] ) ) {
				// Live lost its list part-way: list again from the start (once). Files already
				// downloaded are skipped, so nothing is copied twice.
				$state['files_relisted'] = true;
				$state['files_token']    = wp_generate_password( 20, false );
				$state['files_offset']   = 0;
				$state['files_done']     = 0;
				continue;
			}
			if ( is_wp_error( $res ) ) {
				$state['errors'][]   = 'Could not list live\'s uploads: ' . $res->get_error_message() . ' (database copied; media skipped)';
				$state['files_offset'] = -1;
				continue;
			}
			$state['queue']        = $res['files'];
			$state['files_total']  = isset( $res['total'] ) ? (int) $res['total'] : $state['files_total'];
			// Stop on "done", an empty page, or a page that doesn't move forward: never ask twice.
			$stuck                 = empty( $res['files'] ) || (int) $res['next'] <= (int) $state['files_offset'];
			$state['files_offset'] = ( ! empty( $res['done'] ) || $stuck ) ? -1 : (int) $res['next'];
		}
		return $state;
	}

	private static function swap( array &$state ) {
		global $wpdb;
		$renames = array();
		$moves   = array();
		$drops   = array();
		foreach ( $state['tables'] as $t ) {
			$tmp  = self::tmp_name( $t['name'] );
			$live = $wpdb->prefix . $t['name'];
			$old  = $wpdb->prefix . self::OLD . $t['name'];
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tmp ) ) ) !== $tmp ) {
				continue;
			}
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $live ) ) ) === $live ) {
				$renames[ $live ] = $old;
				$drops[]          = $old;
			}
			$moves[ $tmp ] = $live;
		}
		if ( ! $moves ) {
			return new WP_Error( 'livepull_swap', 'Nothing was copied.' );
		}
		$renames = array_merge( $renames, $moves ); // Current tables out of the way first.
		if ( self::cancelled() ) {
			return new WP_Error( 'livepull_cancelled', 'Cancelled. Nothing on this site was changed.' );
		}
		// Note "files still to move" inside the copied options table, so it is part of the
		// database the instant it switches in: a request that dies right after the switch can
		// always be resumed, and nothing will mistake the staged files for leftovers.
		$tmp_options = self::tmp_name( 'options' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tmp_options ) ) ) === $tmp_options ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $tmp_options, self::PLACING ) );
			$wpdb->insert( $tmp_options, array( 'option_name' => self::PLACING, 'option_value' => $state['stage'], 'autoload' => 'no' ) );
		}
		// One statement, so every table switches at the same instant.
		$switched = LivePull_Schema::rename( $renames );
		if ( is_wp_error( $switched ) ) {
			return new WP_Error( 'livepull_swap', 'Switching tables failed: ' . $switched->get_error_message() . ' This site was left as it was.' );
		}
		foreach ( $drops as $d ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $d ) );
		}

		// Put back what belongs to this site.
		foreach ( $state['keep'] as $name => $value ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			$wpdb->insert( $wpdb->options, array( 'option_name' => $name, 'option_value' => $value, 'autoload' => in_array( $name, array( 'siteurl', 'home', 'blog_public' ), true ) ? 'yes' : 'no' ) );
		}
		if ( ! empty( $state['remote']['network'] ) ) {
			foreach ( array_diff( self::UPLOAD_PLACE, array_keys( $state['keep'] ) ) as $o ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $o ) );
			}
		}
		if ( ! isset( $state['keep']['livepull_secret'] ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", 'livepull_secret' ) ); // Don't keep live's key here.
		}
		// Never live's push key or push history: this site only accepts pushes if it allowed them itself.
		// Same for the usage stats choice and random ID: this site keeps its own, never live's.
		// Nor live's open approvals and grants (they're live's, not this site's).
		foreach ( array( 'livepull_push', 'livepull_pushes', 'livepull_push_state', 'livepull_stats_on', 'livepull_stats_id', 'livepull_stats_asked', 'livepull_stats_last', 'livepull_allow_plugin_files', 'livepull_full_copy_request', 'livepull_allow_full_copy' ) as $o ) {
			if ( ! isset( $state['keep'][ $o ] ) ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $o ) );
			}
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%' ) );
		// Live's site activity never stays here (an older live may still send it).
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source = %s', LivePull_Config::table(), 'event' ) );
		// Copies kept for "Put back" belonged to this site's old change log, now replaced.
		LivePull_Undo::forget_all();

		// Keep LivePull switched on if it's a normal plugin here.
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		// Live's list of active plugins came across. Keep only plugins installed here (otherwise
		// WordPress switches each missing one off with a warning), use this site's own LivePull
		// folder instead of live's, and list what live runs that isn't installed here.
		$installed = get_plugins();
		$active    = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'active_plugins' ) ) );
		$active    = is_array( $active ) ? $active : array();
		$base      = plugin_basename( LIVEPULL_FILE );
		$keep      = array();
		$missing   = array();
		foreach ( $active as $p ) {
			$p = (string) $p;
			if ( isset( $installed[ $p ] ) && ( empty( $installed[ $p ]['TextDomain'] ) || 'livepull' !== $installed[ $p ]['TextDomain'] ) ) {
				$keep[] = $p;
			} elseif ( ! isset( $installed[ $p ] ) && 'livepull.php' !== basename( $p ) ) {
				$missing[] = '.' === dirname( $p ) ? basename( $p, '.php' ) : dirname( $p );
			}
		}
		if ( isset( $installed[ $base ] ) ) {
			$keep[] = $base; // LivePull stays on (whatever its folder is called on live).
		}
		$keep = array_values( array_unique( $keep ) );
		if ( $keep !== $active ) {
			$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $keep ) ), array( 'option_name' => 'active_plugins' ) );
		}
		if ( $missing ) {
			// Also shown on LivePull's screen after logging in again, in case this message is lost.
			update_option( 'livepull_copy_missing_plugins', $missing, false );
			$state['errors'][] = sprintf( 'Live also runs plugins that aren\'t installed here, so they were left off: %s. Install them here if you need them.', implode( ', ', $missing ) );
		}

		wp_cache_flush();

		// Live may run a different WordPress version: bring the copied database in line with
		// this site's WordPress (exactly what "Update WordPress Database" would do).
		global $wp_db_version;
		$copied_db = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'db_version' ) );
		if ( $copied_db && (int) $wp_db_version !== $copied_db ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			wp_upgrade();
			wp_cache_flush();
		}
		if ( ! empty( $state['remote']['wp_version'] ) && version_compare( $state['remote']['wp_version'], get_bloginfo( 'version' ), '>' ) ) {
			$state['errors'][] = sprintf( 'Live runs WordPress %s but this site runs %s. Update WordPress here (Dashboard → Updates) so they match.', $state['remote']['wp_version'], get_bloginfo( 'version' ) );
		}

		// This database is now a fresh copy of live: pulls continue from this exact point.
		LivePull_Config::mark_as_clone();
		delete_option( 'livepull_clone_detected' );
		update_option( 'livepull_fingerprint', LivePull_Config::fingerprint(), true );
		update_option( 'livepull_remote_home', $state['remote']['home'], false );
		update_option( 'livepull_last_pull', gmdate( 'Y-m-d H:i:s' ), false );
		update_option( 'livepull_full_synced', gmdate( 'Y-m-d H:i:s' ), false );
		update_option( 'livepull_last_full_copy', gmdate( 'Y-m-d H:i:s' ), false );
		$done = self::client()->get( 'db-done' );
		if ( is_wp_error( $done ) ) {
			$state['errors'][] = $done->get_error_message();
		}
		delete_option( 'livepull_full_copy_grant' );
		LivePull_Puller::lock_release_source( 'copy' ); // Live's options table may have brought one along.
		wp_cache_flush();

		if ( ! empty( $state['kept']['file'] ) ) {
			$put = self::restore_local_edits( $state['kept']['file'], (int) $state['cursor0'] );
			if ( is_wp_error( $put ) ) {
				$state['errors'][] = $put->get_error_message();
			} else {
				$state['kept_back']      = $put['kept'];
				$state['kept_conflicts'] = $put['conflicts'];
				$state['errors']         = array_merge( $state['errors'], $put['errors'] );
			}
		}
		return true;
	}

	/* ====================================================== Keeping local edits
	 *
	 * Copy everything replaces the whole database, but anything changed on this site since the
	 * last pull is saved first and put back afterwards, exactly as you left it. Items live also
	 * changed in the meantime keep your version and are listed as conflicts, as in a pull.
	 */

	/**
	 * Content only (posts, pages, media, menus, categories, comments). Settings come from live:
	 * themes and plugins rewrite their own settings on their own, so "changed here" isn't a
	 * reliable sign of an edit, and putting them back can undo live's (menu locations, theme
	 * options).
	 *
	 * @return array{file:string,count:int}|WP_Error
	 */
	private static function save_local_edits() {
		$changed = array_filter( LivePull_Importer::locally_changed(), function ( $key ) {
			return 0 !== strpos( $key, 'option:' );
		}, ARRAY_FILTER_USE_KEY );
		if ( ! $changed ) {
			return array( 'file' => '', 'count' => 0 );
		}
		$maps  = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ), 'comment' => LivePull_Ids::map( 'comment' ) );
		$items = array();
		foreach ( $changed as $key => $action ) {
			list( $type, $sid ) = explode( ':', $key, 2 );
			$item = null;
			if ( 'delete' !== $action ) {
				if ( isset( $maps[ $type ][ $sid ] ) ) {
					$id   = $maps[ $type ][ $sid ];
					$item = 'post' === $type ? LivePull_Exporter::post( $id ) : ( 'term' === $type ? LivePull_Exporter::term( $id ) : LivePull_Exporter::comment( $id ) );
				}
			}
			$items[] = $item ? $item : array( 'type' => $type, 'sync_id' => $sid, 'deleted' => true );
		}
		$dir  = LivePull_Config::work_dir( 'lists' );
		$file = $dir . '/local-edits-' . wp_generate_password( 16, false ) . '.json';
		$json = wp_json_encode( $items );
		if ( ! $dir || false === $json || strlen( $json ) !== (int) file_put_contents( $file, $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new WP_Error( 'livepull_keep_local', 'Couldn\'t save your local changes before copying (is the disk full?), so nothing was copied.' );
		}
		return array( 'file' => $file, 'count' => count( $items ) );
	}

	/**
	 * Put saved local edits back onto the fresh copy.
	 *
	 * @param string $file    Saved edits.
	 * @param int    $cursor0 This site's position in live's change log before the copy: anything
	 *                        live changed after it is a conflict with a local edit.
	 * @return array{kept:int,conflicts:int,errors:string[]}|WP_Error
	 */
	private static function restore_local_edits( $file, $cursor0 ) {
		global $wpdb;
		$items = json_decode( (string) @file_get_contents( $file ), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		wp_delete_file( $file );
		if ( ! is_array( $items ) ) {
			return new WP_Error( 'livepull_keep_local', 'Your local changes couldn\'t be read back after the copy. They are in the backup taken before it (Backups tab).' );
		}
		// The copied change log is live's: rows after this site's old position are live edits.
		$live_changed = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT object_type, sync_id, user_id, created_at FROM %i WHERE source = 'local' AND id > %d ORDER BY id ASC", LivePull_Config::table(), $cursor0 ) ) as $r ) {
			$live_changed[ $r->object_type . ':' . $r->sync_id ] = $r; // The latest one.
		}

		// Putting content back must not change any settings, but themes and plugins still hold
		// this site's old settings in memory from before the copy and may save them while posts
		// are written (Divi does). Note every setting now, and undo any such change afterwards.
		$opts_before = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i', $wpdb->options ) ) as $o ) {
			$opts_before[ $o->option_name ] = $o->option_value;
		}

		LivePull_Importer::reset_cache();
		$here = array(
			'home'           => home_url(),
			'siteurl'        => site_url(),
			'upload_baseurl' => wp_get_upload_dir()['baseurl'],
		);
		$imp = new LivePull_Importer( LivePull_Puller::client(), $here, array( 'theirs' => true, 'url_replace' => false ) );
		$put = array_values( array_filter( $items, function ( $i ) { return empty( $i['deleted'] ); } ) );
		$rep = $put ? $imp->run( $put ) : array( 'errors' => array(), 'skipped' => array() );

		LivePull_Logger::suspend();
		$maps = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ), 'comment' => LivePull_Ids::map( 'comment' ) );
		foreach ( $items as $i ) {
			if ( empty( $i['deleted'] ) || ! isset( $maps[ $i['type'] ][ $i['sync_id'] ] ) ) {
				continue;
			}
			$id = $maps[ $i['type'] ][ $i['sync_id'] ];
			if ( 'post' === $i['type'] ) {
				wp_delete_post( $id, true );
			} elseif ( 'comment' === $i['type'] ) {
				wp_delete_comment( $id, true );
			} elseif ( 'term' === $i['type'] ) {
				$t = get_term( $id );
				if ( $t && ! is_wp_error( $t ) ) {
					wp_delete_term( $id, $t->taxonomy );
				}
			}
		}
		LivePull_Logger::resume();

		// Still your edits: record them as local changes again (after the importer's own
		// "synced" rows), so pulls keep protecting them, and list the ones live also changed.
		$maps      = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ), 'comment' => LivePull_Ids::map( 'comment' ) );
		$conflicts = array();
		foreach ( $items as $i ) {
			$key = $i['type'] . ':' . $i['sync_id'];
			$id  = isset( $maps[ $i['type'] ][ $i['sync_id'] ] ) ? $maps[ $i['type'] ][ $i['sync_id'] ] : 0;
			$what = LivePull_Importer::describe( $i );
			LivePull_Logger::insert( $i['type'], $i['sync_id'], $id, empty( $i['deleted'] ) ? 'upsert' : 'delete', 'local', array( 'kept', 'label:' . $what['label'] ) );
			if ( isset( $live_changed[ $key ] ) ) {
				$d                 = LivePull_Importer::describe( $i );
				$conflicts[ $key ] = array(
					'key'      => $key,
					'label'    => $d['label'],
					'local_id' => $id,
					'reason'   => empty( $i['deleted'] ) ? 'changed on live and on this site (Copy everything kept yours)' : 'changed on live, but you deleted it locally',
				) + LivePull_Importer::who_changed( array( 'last_change' => LivePull_Rest::last_change( $live_changed[ $key ] ) ) );
			}
		}
		LivePull_Puller::store_conflicts( array( 'conflicts' => $conflicts ) );
		LivePull_Importer::reset_cache();

		$reverted = 0;
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i', $wpdb->options ) ) as $o ) {
			$n = $o->option_name;
			if ( ! array_key_exists( $n, $opts_before ) || $opts_before[ $n ] === $o->option_value
				|| 0 === strpos( $n, 'livepull_' ) || 0 === strpos( $n, '_transient' ) || 0 === strpos( $n, '_site_transient' )
				|| '_children' === substr( $n, -9 ) ) { // Category/term hierarchy caches: WordPress keeps those right.
				continue;
			}
			$wpdb->update( $wpdb->options, array( 'option_value' => $opts_before[ $n ] ), array( 'option_name' => $n ) );
			$reverted++;
		}
		unset( $opts_before );
		if ( $reverted ) {
			wp_cache_flush();
		}
		return array(
			'kept'      => count( $items ),
			'conflicts' => count( $conflicts ),
			'errors'    => array_merge( (array) $rep['errors'], array_map( function ( $s ) { return 'Not put back: ' . $s; }, (array) $rep['skipped'] ) ),
		);
	}
}
