<?php
/**
 * Pushes, staging side: sends the items changed here up to live (see LivePull_Push for the
 * checks live makes). Only content LivePull can match on both sites goes: pages, posts,
 * media, menus, categories and tags, never settings, comments, users or orders.
 *
 * Steps: plan (what changed here, and what live says about each item) → begin (live checks
 * again, takes its lock and opens the push) → media files → items → live writes them →
 * finish. If anything goes wrong after begin, live is told to put everything back.
 *
 * @package LivePull
 */

defined( 'ABSPATH' ) || exit;

final class LivePull_Pusher {

	const REMOTE = 'livepull_push_remote';  // Live's address + push key, from the push code.
	const STATE  = 'livepull_push_state';   // The push in progress.
	const FILE_CHUNK  = 2097152;            // 2 MB of a media file per request.
	const BATCH_BYTES = 2097152;            // About 2 MB of items per request.
	const BATCH_ITEMS = 50;

	/* ============================================================= Connect */

	public static function remote() {
		$r = get_option( self::REMOTE, array() );
		if ( ! is_array( $r ) || empty( $r['url'] ) || empty( $r['key'] ) ) {
			return array();
		}
		$key = self::unseal( (string) $r['key'] );
		if ( '' === $key ) {
			return array();
		}
		// Older copies stored the key in plain text: wrap it the next time it's read.
		if ( $key === $r['key'] && 0 !== strpos( $key, 'enc1' ) ) {
			$r['key'] = self::seal( $key );
			update_option( self::REMOTE, $r, false );
		}
		$r['key'] = $key;
		return $r;
	}

	/**
	 * Save a push code from live. It must be for the same live site this one pulls from: a
	 * push is checked against this site's position in that site's change list.
	 *
	 * @return true|WP_Error
	 */
	public static function connect( $code ) {
		$p = LivePull_Push::parse_code( $code );
		if ( ! $p ) {
			return new WP_Error( 'livepull_push_code', 'That push code isn\'t valid. Copy it again from LivePull on the live site.' );
		}
		list( $url, $key, $expires ) = $p;
		$pull = LivePull_Config::remote();
		if ( '' === $pull ) {
			return new WP_Error( 'livepull_push_code', 'Connect this site to live for pulling first.' );
		}
		$host = function ( $u ) {
			$h = strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) );
			return 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : $h;
		};
		if ( $host( $url ) !== $host( $pull ) ) {
			return new WP_Error( 'livepull_push_code', sprintf( 'That push code is for %s, but this site pulls from %s. Pushes only go to the site you pull from.', $host( $url ), $host( $pull ) ) );
		}
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) && ! LivePull_Client::local_host( $url ) ) {
			return new WP_Error( 'livepull_push_code', 'Pushes only go to a live site over https.' );
		}
		update_option(
			self::REMOTE,
			array(
				'url'     => $url,
				'key'     => self::seal( $key ),
				'expires' => (int) $expires,
			),
			false
		);
		return true;
	}

	public static function disconnect() {
		delete_option( self::REMOTE );
	}

	/**
	 * Store the push key encrypted with a key derived from wp_salt( 'auth' ), so a database
	 * dump of the staging site does not contain the live push code in plain text.
	 *
	 * @param string $plain The push key.
	 * @return string
	 */
	private static function seal( $plain ) {
		$key = hash( 'sha256', wp_salt( 'auth' ), true );
		$iv  = random_bytes( 12 );
		$tag = '';
		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$ct = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			if ( false !== $ct && 16 === strlen( $tag ) ) {
				return 'enc1.' . base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- wrapping a secret, not obfuscation.
			}
		}
		$iv  = random_bytes( 16 );
		$ct  = openssl_encrypt( $plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		$mac = hash_hmac( 'sha256', $iv . $ct, $key, true );
		return 'enc1c.' . base64_encode( $iv . $mac . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- wrapping a secret, not obfuscation.
	}

	/**
	 * Read a push key stored by seal(), or a plain key from an older copy.
	 *
	 * @param string $stored Value from the option (encrypted or, for older copies, plain).
	 * @return string The push key, or '' if it cannot be read.
	 */
	private static function unseal( $stored ) {
		$stored = (string) $stored;
		if ( 0 !== strpos( $stored, 'enc1.' ) && 0 !== strpos( $stored, 'enc1c.' ) ) {
			return $stored; // Plain text from before this wrapping was added.
		}
		$key = hash( 'sha256', wp_salt( 'auth' ), true );
		$raw = base64_decode( substr( $stored, strpos( $stored, '.' ) + 1 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- unwrapping a secret.
		if ( false === $raw ) {
			return '';
		}
		if ( 0 === strpos( $stored, 'enc1c.' ) ) {
			if ( strlen( $raw ) < 49 ) {
				return '';
			}
			$iv  = substr( $raw, 0, 16 );
			$mac = substr( $raw, 16, 32 );
			$ct  = substr( $raw, 48 );
			if ( ! hash_equals( $mac, hash_hmac( 'sha256', $iv . $ct, $key, true ) ) ) {
				return '';
			}
			$plain = openssl_decrypt( $ct, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
			return false === $plain ? '' : $plain;
		}
		if ( strlen( $raw ) < 29 ) {
			return '';
		}
		$iv    = substr( $raw, 0, 12 );
		$tag   = substr( $raw, 12, 16 );
		$ct    = substr( $raw, 28 );
		$plain = openssl_decrypt( $ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		return false === $plain ? '' : $plain;
	}

	private static function client() {
		$r = self::remote();
		return LivePull_Client::for_push( $r['url'], $r['key'] );
	}

	/* ================================================================ Plan */

	/** Keys changed here that a push can send. */
	private static function pushable() {
		$out = array();
		$maps = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		foreach ( LivePull_Importer::locally_changed() as $key => $action ) {
			if ( ! preg_match( '/^(post|term):(.+)$/', $key, $m ) ) {
				continue;
			}
			// Only kinds of content this site syncs (its Settings): a Divi Library item or a
			// form here isn't offered unless that kind is switched on.
			$id = isset( $maps[ $m[1] ][ $m[2] ] ) ? (int) $maps[ $m[1] ][ $m[2] ] : 0;
			if ( $id && 'post' === $m[1] && ! LivePull_Config::post_type_ok( get_post_type( $id ) ) ) {
				continue;
			}
			if ( $id && 'term' === $m[1] ) {
				$t = get_term( $id );
				if ( $t && ! is_wp_error( $t ) && ! LivePull_Config::taxonomy_ok( $t->taxonomy ) ) {
					continue;
				}
			}
			$out[ $key ] = $action;
		}
		return $out;
	}

	/**
	 * Everything changed here since the last pull, with what live says about each item.
	 *
	 * @return array|WP_Error { items: list of rows, skipped: settings and comments not pushed }
	 */
	public static function plan() {
		if ( ! self::remote() ) {
			return new WP_Error( 'livepull_push_code', 'Paste the push code from live first.' );
		}
		$res = self::ask_plan();
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// Pushes from here that were undone on live: their items are this site's changes again.
		if ( ! empty( $res['undone'] ) ) {
			$maps = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
			foreach ( (array) $res['undone'] as $key ) {
				if ( ! is_string( $key ) || ! preg_match( '/^(post|term):([a-f0-9]{32})$/', $key, $m ) ) {
					continue;
				}
				$id = isset( $maps[ $m[1] ][ $m[2] ] ) ? (int) $maps[ $m[1] ][ $m[2] ] : 0;
				LivePull_Logger::insert( $m[1], $m[2], $id, $id ? 'upsert' : 'delete', 'local' );
			}
			update_option( 'livepull_push_undone_since', (int) $res['now'], false );
			$res = self::ask_plan();
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		} elseif ( isset( $res['now'] ) ) {
			update_option( 'livepull_push_undone_since', (int) $res['now'], false );
		}

		$changed   = self::pushable();
		$maps      = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		$rows      = array();
		$undecided = self::pull_undecided();
		foreach ( $changed as $key => $action ) {
			list( $type, $sid ) = explode( ':', $key, 2 );
			$live  = isset( $res['items'][ $key ] ) ? (array) $res['items'][ $key ] : array();
			$id    = isset( $maps[ $type ][ $sid ] ) ? (int) $maps[ $type ][ $sid ] : 0;
			$id    = $id && self::exists( $type, $id ) ? $id : 0;
			$gone  = 'delete' === $action || ! $id;
			$label = $gone ? ( ! empty( $live['label'] ) ? (string) $live['label'] : '' ) : LivePull_Importer::display_label( $key, $id, '' );
			if ( $gone && empty( $live['on_live'] ) ) {
				continue; // Made and deleted here only: nothing to do on live.
			}
			$kind = '';
			$menu = isset( $live['menu'] ) ? (string) $live['menu'] : '';
			if ( 'post' === $type && $id ) {
				$kind = (string) get_post_type( $id );
				if ( 'nav_menu_item' === $kind ) {
					$ids  = wp_get_object_terms( $id, 'nav_menu', array( 'fields' => 'ids' ) );
					$menu = is_array( $ids ) && $ids ? (string) LivePull_Ids::for_term( (int) $ids[0] ) : $menu;
				}
			} elseif ( 'term' === $type && $id ) {
				$t    = get_term( $id );
				$kind = $t && ! is_wp_error( $t ) ? $t->taxonomy : '';
				if ( 'nav_menu' === $kind ) {
					$menu = $sid;
				}
			}
			if ( $gone && ! empty( $live['children'] ) ) {
				/* translators: %d: number of pages */
				$label .= ' ' . sprintf( _n( '(on live, %d page sits under it: its address will change)', '(on live, %d pages sit under it: their addresses will change)', (int) $live['children'], 'livepull' ), (int) $live['children'] );
			}
			$rows[] = array(
				'key'      => $key,
				'label'    => '' !== $label ? $label : __( '(an item deleted here)', 'livepull' ),
				'action'   => $gone ? 'delete' : ( empty( $live['on_live'] ) ? 'new' : 'edit' ),
				'conflict' => ! empty( $live['conflict'] ) || isset( $undecided[ $key ] ),
				'menu'     => $menu,
				'kind'     => $kind,
				'blocked'  => $gone && isset( $live['label'] ) && 0 === strpos( (string) $live['label'], 'Media ' )
					? __( 'Media is never deleted by a push. Delete it on live by hand if you need to.', 'livepull' )
					/* translators: %s: file name */
					: ( ! empty( $live['refused'] ) ? (string) $live['refused']
					/* translators: %s: file name */
					: ( ! empty( $live['clash'] ) ? sprintf( __( 'Live already has a different file called %s. Upload it again here under another name to push it.', 'livepull' ), (string) $live['clash'] ) : '' ) ),
			);
		}
		// Menus: the menu row's name.
		$menus = array();
		foreach ( $rows as $r ) {
			if ( '' !== $r['menu'] && ! isset( $menus[ $r['menu'] ] ) ) {
				$tid                  = isset( $maps['term'][ $r['menu'] ] ) ? (int) $maps['term'][ $r['menu'] ] : 0;
				$t                    = $tid ? get_term( $tid ) : null;
				$menus[ $r['menu'] ] = $t && ! is_wp_error( $t ) ? $t->name : __( '(menu)', 'livepull' );
			}
		}
		$skipped = array();
		foreach ( LivePull_Importer::locally_changed() as $key => $action ) {
			if ( 0 === strpos( $key, 'option:' ) ) {
				$skipped[] = LivePull_Importer::setting_label( LivePull_Importer::option_name( substr( $key, 7 ) ) );
			} elseif ( 0 === strpos( $key, 'comment:' ) ) {
				$skipped[] = __( 'a comment', 'livepull' );
			}
		}
		return array(
			'items'   => $rows,
			'menus'   => $menus,
			'skipped' => array_values( array_unique( $skipped ) ),
			'unsaved' => self::unsaved_edits(),
			'expires' => isset( $res['expires'] ) ? (int) $res['expires'] : 0,
		);
	}

	/**
	 * Pages and posts with changes that were only autosaved (an Elementor or block editor
	 * autosave newer than the page itself). Those changes aren't on the page yet, so they can't be
	 * pushed until someone presses Update or Publish.
	 *
	 * @return array Titles, at most 20.
	 */
	public static function unsaved_edits() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- autosaves vs their pages, checked fresh before each push (no API joins the two).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_type FROM %i a JOIN %i p ON p.ID = a.post_parent
				 WHERE a.post_type = 'revision' AND a.post_name LIKE %s AND a.post_modified_gmt > p.post_modified_gmt
				 AND p.post_status NOT IN ('auto-draft','trash','inherit') ORDER BY a.post_modified_gmt DESC LIMIT 50",
				$wpdb->posts,
				$wpdb->posts,
				'%' . $wpdb->esc_like( '-autosave-v1' )
			)
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			if ( LivePull_Config::post_type_ok( $r->post_type ) && LivePull_Push::post_type_pushable( $r->post_type ) && count( $out ) < 20 ) {
				$out[ (int) $r->ID ] = '' !== $r->post_title ? html_entity_decode( $r->post_title, ENT_QUOTES, 'UTF-8' ) : '#' . (int) $r->ID;
			}
		}
		return array_values( $out );
	}

	private static function ask_plan() {
		// Each changed media item's file, so live can say if that name is already taken there.
		$files = array();
		$types = array(); // So live can say up front if it won't take something.
		$map   = LivePull_Ids::map( 'post' );
		$tmap  = LivePull_Ids::map( 'term' );
		foreach ( array_keys( self::pushable() ) as $key ) {
			$sid = substr( $key, 5 );
			if ( 0 === strpos( $key, 'post:' ) && isset( $map[ $sid ] ) ) {
				$types[ $key ] = (string) get_post_type( $map[ $sid ] );
				if ( 'attachment' === $types[ $key ] ) {
					$files[ $key ] = (string) get_post_meta( $map[ $sid ], '_wp_attached_file', true );
				}
			} elseif ( 0 === strpos( $key, 'term:' ) && isset( $tmap[ $sid ] ) ) {
				$t = get_term( $tmap[ $sid ] );
				$types[ $key ] = $t && ! is_wp_error( $t ) ? $t->taxonomy : '';
			}
		}
		return self::client()->post( 'push/plan', array(
			'files'        => $files,
			'types'        => $types,
			'keys'         => array_keys( self::pushable() ),
			'cursor'       => (int) get_option( 'livepull_cursor', 0 ),
			'pulled'       => (bool) get_option( 'livepull_last_pull' ), // Has pulled, even if live's change list was empty then.
			'site_key'     => LivePull_Config::site_key(),
			'undone_since' => (int) get_option( 'livepull_push_undone_since', 0 ),
		) );
	}

	/* =============================================================== Start */

	/**
	 * Package the chosen items (and anything they need that live doesn't have), then open
	 * the push on live.
	 *
	 * @param string[] $keys  Items to push.
	 * @param string[] $force Items changed on live too, to push anyway.
	 * @return array|WP_Error state for step()
	 */
	public static function start( array $keys, array $force = array(), $source = 'manual' ) {
		global $wpdb;
		if ( ! self::remote() ) {
			return new WP_Error( 'livepull_push_code', 'Paste the push code from live first.' );
		}
		$changed = self::pushable();
		$keys    = array_values( array_unique( array_filter( array_map( 'strval', $keys ), function ( $k ) use ( $changed ) {
			return isset( $changed[ $k ] );
		} ) ) );
		$force   = array_values( array_intersect( array_map( 'strval', $force ), $keys ) );
		if ( ! $keys ) {
			return new WP_Error( 'livepull_push_empty', 'Nothing to push: tick at least one item that changed here.' );
		}
		// A conflict or held-back item from the last pull goes only with "Replace live's version".
		$open = array_diff( array_keys( array_intersect_key( self::pull_undecided(), array_flip( $keys ) ) ), $force );
		if ( $open ) {
			$labels = array();
			$m      = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
			foreach ( $open as $k ) {
				list( $t, $sid ) = explode( ':', $k, 2 );
				$labels[] = LivePull_Importer::display_label( $k, isset( $m[ $t ][ $sid ] ) ? $m[ $t ][ $sid ] : 0, $k );
			}
			return new WP_Error( 'livepull_push_conflict', sprintf( 'Your last pull left these for you to decide, because live has a version you haven\'t taken in: %s. Settle them under Conflicts, or tick "Replace live\'s version" to push over live\'s.', implode( ', ', $labels ) ), array( 'conflicts' => array_values( $open ) ) );
		}
		$lock = LivePull_Puller::lock_acquire( 'push' );
		if ( '' === $lock ) {
			return new WP_Error( 'livepull_locked', 'A pull, copy or push is already running on this site. Try again when it has finished.' );
		}
		$log_mark = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', LivePull_Config::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- LivePull's own change-log table; the current position must be read fresh, never cached.

		$maps  = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		$items = array();
		foreach ( $keys as $key ) {
			list( $type, $sid ) = explode( ':', $key, 2 );
			$id = isset( $maps[ $type ][ $sid ] ) ? (int) $maps[ $type ][ $sid ] : 0;
			$id = $id && self::exists( $type, $id ) ? $id : 0;
			if ( 'delete' === $changed[ $key ] || ! $id ) {
				$items[ $key ] = LivePull_Exporter::tombstone( $type, $sid );
				continue;
			}
			$item = 'post' === $type ? LivePull_Exporter::post( $id ) : LivePull_Exporter::term( $id );
			if ( ! $item ) {
				LivePull_Puller::lock_release( $lock );
				return new WP_Error( 'livepull_push_item', sprintf( '%s can\'t be pushed (LivePull doesn\'t copy that kind of content).', LivePull_Importer::display_label( $key, $id, $key ) ) );
			}
			$items[ $key ] = $item;
		}

		// Anything the chosen items refer to that live doesn't have yet goes too.
		$deps = array();
		for ( $round = 0; $round < 20; $round++ ) {
			$want = array( 'post' => array(), 'term' => array() );
			foreach ( array_merge( $items, $deps ) as $item ) {
				foreach ( self::references( $item ) as $ref ) {
					list( $type, $sid ) = explode( ':', $ref, 2 );
					if ( ! isset( $items[ $ref ] ) && ! isset( $deps[ $ref ] ) ) {
						$want[ $type ][ $sid ] = true;
					}
				}
			}
			if ( ! $want['post'] && ! $want['term'] ) {
				break;
			}
			$miss = self::client()->post( 'push/missing', array( 'post' => array_keys( $want['post'] ), 'term' => array_keys( $want['term'] ) ) );
			if ( is_wp_error( $miss ) ) {
				LivePull_Puller::lock_release( $lock );
				return $miss;
			}
			$added = 0;
			foreach ( array( 'post', 'term' ) as $type ) {
				foreach ( (array) $miss[ $type ] as $sid ) {
					$ref = $type . ':' . $sid;
					if ( isset( $deps[ $ref ] ) || ! isset( $want[ $type ][ $sid ] ) ) {
						continue;
					}
					$id   = isset( $maps[ $type ][ $sid ] ) ? (int) $maps[ $type ][ $sid ] : 0;
					$item = $id ? ( 'post' === $type ? LivePull_Exporter::post( $id ) : LivePull_Exporter::term( $id ) ) : null;
					if ( ! $item ) {
						LivePull_Puller::lock_release( $lock );
						return new WP_Error( 'livepull_push_item', 'Something the chosen items refer to is missing on both sites, so the push can\'t go ahead safely.' );
					}
					$deps[ $ref ] = $item;
					$added++;
				}
			}
			if ( ! $added ) {
				break;
			}
		}

		// Media files: every file of every media item going up, with its size and checksum.
		$files   = array();
		$uploads = wp_get_upload_dir();
		foreach ( array_merge( $items, $deps ) as $item ) {
			foreach ( isset( $item['files'] ) ? (array) $item['files'] : array() as $f ) {
				$path = isset( $f['path'] ) ? (string) $f['path'] : '';
				$abs  = LivePull_Importer::safe_dest( $path );
				if ( $abs && is_file( $abs ) && ! isset( $files[ $path ] ) ) {
					$files[ $path ] = array( 'path' => $path, 'size' => (int) filesize( $abs ), 'sha1' => sha1_file( $abs ) );
				}
			}
		}

		// Kept on disk between requests (can be large).
		$all  = array_values( array_merge( $items, $deps ) );
		$file = LivePull_Config::work_dir( 'lists' ) . '/push-' . wp_generate_password( 16, false ) . '.json';
		$json = wp_json_encode( $all );
		if ( false !== $json && strlen( $json ) > LivePull_Push::MAX_ITEMS_SIZE ) {
			LivePull_Puller::lock_release( $lock );
			/* translators: 1: size in MB, 2: limit in MB */
			return new WP_Error( 'livepull_push_big', sprintf( __( 'That\'s too much for one push (%1$s MB of content; the limit is %2$s MB, so live never runs short of memory). Untick some items and push in two or more parts. Media files don\'t count towards this.', 'livepull' ), number_format_i18n( strlen( $json ) / 1048576, 1 ), number_format_i18n( LivePull_Push::MAX_ITEMS_SIZE / 1048576 ) ) );
		}
		if ( false === $json || strlen( $json ) !== (int) file_put_contents( $file, $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			wp_delete_file( $file ); // Never leave a half-written list behind.
			LivePull_Puller::lock_release( $lock );
			return new WP_Error( 'livepull_push_disk', 'Couldn\'t prepare the push (is this site\'s disk full?).' );
		}

		$begin = self::client()->post( 'push/begin', array(
			'keys'     => $keys,
			'force'    => $force,
			'deps'     => array_keys( $deps ),
			'cursor'   => (int) get_option( 'livepull_cursor', 0 ),
			'pulled'   => (bool) get_option( 'livepull_last_pull' ), // Has pulled, even if live's change list was empty then.
			'site_key' => LivePull_Config::site_key(),
			'staging'  => array( 'home' => home_url(), 'siteurl' => site_url(), 'upload_baseurl' => $uploads['baseurl'] ),
			'files'    => array_values( $files ),
		) );
		if ( is_wp_error( $begin ) ) {
			wp_delete_file( $file );
			LivePull_Puller::lock_release( $lock );
			if ( 'livepull_push_deleted_dep' === $begin->get_error_code() ) {
				$data   = $begin->get_error_data();
				$labels = array();
				$maps   = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
				foreach ( isset( $data['data']['deps'] ) ? (array) $data['data']['deps'] : array() as $k ) {
					list( $t, $sid ) = explode( ':', (string) $k, 2 ) + array( '', '' );
					$labels[] = LivePull_Importer::display_label( $k, isset( $maps[ $t ][ $sid ] ) ? $maps[ $t ][ $sid ] : 0, $k );
				}
				/* translators: %s: list of items */
				return new WP_Error( 'livepull_push_deleted_dep', sprintf( __( 'Some of what you\'re pushing uses things that were deleted on live (by the client, or from another staging site): %s. Pushing would bring them back, so nothing was sent. Pull first to see the deletions, then change what you push, or put them back on live yourself.', 'livepull' ), implode( ', ', $labels ) ) );
			}
			return $begin;
		}
		$queue = array();
		foreach ( (array) $begin['files'] as $path ) {
			if ( isset( $files[ $path ] ) ) {
				$queue[] = array( 'path' => $path, 'size' => $files[ $path ]['size'], 'offset' => 0 );
			}
		}
		$state = array(
			'id'       => (string) $begin['id'],
			'token'    => (string) $begin['token'],
			'lock'     => $lock,
			'phase'    => 'files',
			'files'    => $queue,
			'file'     => $file,
			'sent'     => 0,
			'total'    => count( $all ),
			'keys'     => $keys,
			'deps'     => array_keys( $deps ),
			'log_mark' => $log_mark,
			'source'   => $source,
			'done'     => false,
			'touched'  => time(),
			'progress' => array( 'files' => count( $queue ), 'files_done' => 0, 'items' => count( $all ), 'applied' => 0 ),
		);
		update_option( self::STATE, $state, false );
		return $state;
	}

	/** The object is really there (an ID can outlive its object in a stray meta row). */
	/**
	 * Items the last pull left for you to decide (conflicts not yet settled with "Keep mine")
	 * or held back: live has a version you haven't taken in, so pushing over it needs a choice.
	 *
	 * @return array<string,true>
	 */
	private static function pull_undecided() {
		$out = array();
		foreach ( array_keys( LivePull_Puller::conflicts() ) as $k ) {
			if ( ! LivePull_Puller::is_kept( (string) $k ) ) {
				$out[ (string) $k ] = true;
			}
		}
		foreach ( array_keys( LivePull_Puller::held() ) as $k ) {
			$out[ (string) $k ] = true;
		}
		return $out;
	}

	private static function exists( $type, $id ) {
		if ( 'post' === $type ) {
			// In this site's Bin counts as deleted: offered as a deletion (unticked), never as an edit.
			return get_post( $id ) && 'trash' !== get_post_status( $id );
		}
		$t = get_term( $id );
		return $t && ! is_wp_error( $t );
	}

	/** "type:sync_id" of everything an exported item points at. */
	private static function references( array $item ) {
		$out = array();
		if ( ! empty( $item['idmap'] ) && is_array( $item['idmap'] ) ) {
			foreach ( array( 'post', 'term' ) as $type ) {
				foreach ( isset( $item['idmap'][ $type ] ) ? (array) $item['idmap'][ $type ] : array() as $sid ) {
					$out[] = $type . ':' . $sid;
				}
			}
		}
		if ( ! empty( $item['terms'] ) && is_array( $item['terms'] ) ) {
			foreach ( $item['terms'] as $sids ) {
				foreach ( (array) $sids as $sid ) {
					$out[] = 'term:' . $sid;
				}
			}
		}
		$self = $item['type'] . ':' . $item['sync_id'];
		return array_values( array_diff( array_unique( $out ), array( $self ) ) );
	}

	/* ================================================================ Step */

	/**
	 * Do the next piece of work (a file chunk, a batch of items, or a chunk of writing on live)
	 * for up to $budget seconds.
	 *
	 * @return array|WP_Error updated state; 'done' and 'report' when finished.
	 */
	public static function step( array $state, $budget = 8 ) {
		$t0 = microtime( true );
		$busy = 0;
		do {
			$r = self::step_once( $state );
			if ( is_wp_error( $r ) && 'livepull_push_step_busy' === $r->get_error_code() && $busy < 30 ) {
				// Live is still finishing the last step (a slow request): wait, then carry on.
				++$busy;
				sleep( 2 );
				$state['touched'] = time();
				update_option( self::STATE, $state, false );
				continue;
			}
			if ( is_wp_error( $r ) ) {
				$outcome = self::abort( $state, $r->get_error_message() );
				return new WP_Error( $r->get_error_code(), $outcome, $r->get_error_data() );
			}
			$busy = 0;
			$state            = $r;
			$state['touched'] = time();
			if ( ! empty( $state['done'] ) ) {
				delete_option( self::STATE ); // Finished: nothing left to resume or stop.
				break;
			}
			update_option( self::STATE, $state, false );
			LivePull_Puller::lock_renew( $state['lock'] );
		} while ( ! $state['done'] && ( 0 == $budget || microtime( true ) - $t0 < $budget ) ); // phpcs:ignore Universal.Operators.StrictComparisons -- 0 or 0.0.
		return $state;
	}

	private static function step_once( array $state ) {
		$c = self::client();
		if ( 'files' === $state['phase'] ) {
			if ( ! $state['files'] ) {
				$state['phase'] = 'items';
				return $state;
			}
			$f   = $state['files'][0];
			$abs = LivePull_Importer::safe_dest( $f['path'] );
			$fh  = $abs ? fopen( $abs, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( ! $fh ) {
				return new WP_Error( 'livepull_push_file', 'A media file disappeared from this site during the push: ' . $f['path'] );
			}
			fseek( $fh, (int) $f['offset'] );
			$data = (string) fread( $fh, self::FILE_CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$last = (int) $f['offset'] + strlen( $data ) >= (int) $f['size'];
			$res  = $c->post( 'push/file', array( 'token' => $state['token'], 'path' => $f['path'], 'offset' => (int) $f['offset'], 'data' => base64_encode( $data ), 'last' => $last ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- file content as JSON.
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			if ( $last ) {
				array_shift( $state['files'] );
				$state['progress']['files_done']++;
			} else {
				$state['files'][0]['offset'] = (int) $f['offset'] + strlen( $data );
			}
			return $state;
		}
		if ( 'items' === $state['phase'] ) {
			$all = json_decode( (string) file_get_contents( $state['file'] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( ! is_array( $all ) ) {
				return new WP_Error( 'livepull_push_disk', 'The prepared push went missing on this site.' );
			}
			if ( $state['sent'] >= count( $all ) ) {
				$state['phase'] = 'apply';
				return $state;
			}
			$batch = array();
			$bytes = 0;
			for ( $i = $state['sent']; $i < count( $all ) && count( $batch ) < self::BATCH_ITEMS; $i++ ) {
				$size = strlen( (string) wp_json_encode( $all[ $i ] ) );
				if ( $batch && $bytes + $size > self::BATCH_BYTES ) {
					break;
				}
				$batch[] = $all[ $i ];
				$bytes  += $size;
			}
			$res = $c->post( 'push/items', array( 'token' => $state['token'], 'items' => $batch ) );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$state['sent'] += count( $batch );
			return $state;
		}
		if ( 'apply' === $state['phase'] ) {
			$res = $c->post( 'push/apply', array( 'token' => $state['token'] ) );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$state['progress']['applied'] = (int) $res['applied'];
			if ( ! empty( $res['done'] ) ) {
				$state['phase'] = 'finish';
			}
			return $state;
		}
		// finish
		$res = $c->post( 'push/finish', array( 'token' => $state['token'] ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$state['report'] = (array) $res['report'];
		// Live's place after its own record of this push, given only when the client changed
		// nothing there since this site's last pull: nothing new to pull from that push.
		if ( ! empty( $res['cursor'] ) && (int) $res['cursor'] > (int) get_option( 'livepull_cursor', 0 ) ) {
			update_option( 'livepull_cursor', (int) $res['cursor'], false );
		}
		self::finished( $state );
		$state['done'] = true;
		return $state;
	}

	/**
	 * Live has the pushed items now: on this site they are no longer "changed since the last
	 * pull", unless they were edited again during the push.
	 */
	private static function finished( array $state ) {
		global $wpdb;
		$maps  = array( 'post' => LivePull_Ids::map( 'post' ), 'term' => LivePull_Ids::map( 'term' ) );
		$again = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- LivePull's own change-log table; must be read fresh, never cached.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT object_type, sync_id FROM %i WHERE source = 'local' AND id > %d", LivePull_Config::table(), (int) $state['log_mark'] ) ) as $r ) {
			$again[ $r->object_type . ':' . $r->sync_id ] = true;
		}
		foreach ( array_merge( $state['keys'], $state['deps'] ) as $key ) {
			if ( isset( $again[ $key ] ) ) {
				continue;
			}
			list( $type, $sid ) = explode( ':', $key, 2 );
			$id = isset( $maps[ $type ][ $sid ] ) ? (int) $maps[ $type ][ $sid ] : 0;
			LivePull_Logger::insert( $type, $sid, $id, $id ? 'synced' : 'delete', 'sync' );
			LivePull_Puller::forget_conflict( $key );
		}
		// Pushed with "Replace live's version": no longer held back for a later pull.
		LivePull_Puller::forget_held( array_merge( $state['keys'], $state['deps'] ) );
		wp_delete_file( $state['file'] );
		LivePull_Puller::lock_release( $state['lock'] );
		delete_option( self::STATE );
		$r = $state['report'];
		LivePull_History::add( 'push', array(
			'created' => isset( $r['created'] ) ? $r['created'] : array(),
			'updated' => isset( $r['updated'] ) ? $r['updated'] : array(),
			'deleted' => isset( $r['deleted'] ) ? $r['deleted'] : array(),
			'skipped' => isset( $r['skipped'] ) ? $r['skipped'] : array(),
			'files'   => isset( $r['files'] ) ? (int) $r['files'] : 0,
		), array( 'source' => $state['source'], 'note' => 'Pushed to live (push ' . $state['id'] . ')' ) );
	}

	/** Something went wrong: ask live to put everything back, and tidy up here. */
	/** @return string What happened, for the person pushing. */
	public static function abort( array $state, $why = '' ) {
		$why  = (string) $why;
		$note = 'Push stopped; live was put back as it was';
		$msg  = $why;
		if ( ! empty( $state['token'] ) ) {
			$r = self::client()->post( 'push/rollback', array( 'token' => $state['token'], 'reason' => $why ) );
			if ( is_wp_error( $r ) && 'livepull_push_gone' === $r->get_error_code() ) {
				// Already closed on live: put back already (live says so in the error), or it
				// actually finished and only the answer was lost.
				$note = 'Push stopped; live says this push is already closed';
				if ( false === strpos( $why, 'put back' ) ) {
					$msg .= ' Live says this push is already closed: check Recent pushes on live to see whether it finished or was put back.';
				}
			} elseif ( is_wp_error( $r ) ) {
				$note = 'Push stopped; live could not confirm it was put back';
				$msg .= ' Live couldn\'t confirm it was put back (' . $r->get_error_message() . '). It puts an unfinished push back by itself within about 15 minutes; check Recent pushes on live.';
			} elseif ( ! empty( $r['kept'] ) ) {
				$note = 'Push stopped; live was put back except for what the client edited meanwhile';
				$msg .= ' Live was put back, except: ' . $r['kept'];
			} elseif ( false === strpos( $why, 'put back' ) ) {
				$msg .= ' Live was put back as it was.';
			}
		}
		if ( ! empty( $state['file'] ) ) {
			wp_delete_file( $state['file'] );
		}
		if ( ! empty( $state['lock'] ) ) {
			LivePull_Puller::lock_release( $state['lock'] );
		}
		delete_option( self::STATE );
		LivePull_History::add( 'push', array( 'errors' => array( LivePull_Config::scrub( $msg ) ) ), array( 'source' => isset( $state['source'] ) ? $state['source'] : 'manual', 'note' => $note ) );
		return $msg;
	}

	/** A push left half-way (browser closed): live puts it back by itself; tidy up here. */
	public static function current() {
		$s = get_option( self::STATE );
		return is_array( $s ) && empty( $s['done'] ) ? $s : null;
	}
}
