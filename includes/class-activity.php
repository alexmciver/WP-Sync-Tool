<?php
/**
 * Site events for the change log: plugins and themes, logins, users and settings. These are
 * recorded alongside content changes so the change log reads like an activity log ("Steve
 * switched on Rank Math, then changed the site title"), but they are never pulled or pushed:
 * they are stored with source 'event', which syncing never reads.
 *
 * Never recorded: passwords or the values of anything that looks like a key or secret (only
 * that it changed), IP addresses, and plugins' private records: a setting counts only if it is
 * registered as a setting (WordPress's own and plugins' settings screens) and a logged-in
 * administrator changed it.
 *
 * @package LivePull
 */

defined( 'ABSPATH' ) || exit;

// LivePull's own log table, through $wpdb with prepared values; never cached (see class-logger.php).
// phpcs:disable WordPress.DB.DirectDatabaseQuery

final class LivePull_Activity {

	/** Source value of event rows in the log table. */
	const SOURCE = 'event';

	/** Settings changed in this request: option => [ old, new ] (one row per setting, written at the end). */
	private static $settings = array();

	/** Versions before an update in this request (plugin file or theme => version), and replaced packages. */
	private static $before   = array();
	private static $replaced = false;

	public static function init() {
		$on = ! defined( 'LIVEPULL_RECORD_ACTIVITY' ) || LIVEPULL_RECORD_ACTIVITY;
		if ( ! apply_filters( 'livepull_record_activity', $on ) ) {
			return;
		}
		add_action( 'activated_plugin', array( __CLASS__, 'plugin_on' ), 10, 1 );
		add_action( 'deactivated_plugin', array( __CLASS__, 'plugin_off' ), 10, 1 );
		add_action( 'deleted_plugin', array( __CLASS__, 'plugin_deleted' ), 10, 2 );
		add_filter( 'upgrader_pre_install', array( __CLASS__, 'before_install' ), 10, 2 );
		add_action( 'upgrader_overwrote_package', array( __CLASS__, 'overwrote' ), 10, 0 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'installed' ), 10, 2 );
		add_action( 'switch_theme', array( __CLASS__, 'theme_switched' ), 10, 3 );
		add_action( 'deleted_theme', array( __CLASS__, 'theme_deleted' ), 10, 2 );
		add_action( 'wp_login', array( __CLASS__, 'login' ), 10, 2 );
		add_action( 'wp_login_failed', array( __CLASS__, 'login_failed' ), 10, 1 );
		add_action( 'user_register', array( __CLASS__, 'user_added' ), 10, 1 );
		add_action( 'set_user_role', array( __CLASS__, 'user_role' ), 10, 3 );
		add_action( 'delete_user', array( __CLASS__, 'user_deleted' ), 10, 1 );
		add_action( 'profile_update', array( __CLASS__, 'user_updated' ), 10, 3 );
		add_action( 'updated_option', array( __CLASS__, 'option_changed' ), 10, 3 );
		add_action( 'added_option', array( __CLASS__, 'option_added' ), 10, 2 );
		add_action( 'customize_save_after', array( __CLASS__, 'customizer_saved' ), 10, 1 );
		add_action( 'updated_option', array( __CLASS__, 'menu_locations' ), 10, 3 );
		add_action( 'shutdown', array( __CLASS__, 'flush_settings' ), 1 );
	}

	/* --------------------------------------------------------------- Plugins */

	public static function plugin_on( $file ) {
		self::add( 'plg_on', 'plugin:' . $file, self::plugin_name( $file ) );
	}

	public static function plugin_off( $file ) {
		self::add( 'plg_off', 'plugin:' . $file, self::plugin_name( $file ) );
	}

	public static function plugin_deleted( $file, $deleted ) {
		if ( $deleted ) {
			self::add( 'plg_del', 'plugin:' . $file, self::plugin_name( $file ) );
		}
	}

	/** Note the version before an update, so a failed update isn't listed as done. */
	public static function before_install( $ok, $extra ) {
		if ( is_array( $extra ) && ! empty( $extra['plugin'] ) ) {
			self::$before[ 'plugin:' . $extra['plugin'] ] = self::plugin_version( (string) $extra['plugin'] );
		} elseif ( is_array( $extra ) && ! empty( $extra['theme'] ) ) {
			$t = wp_get_theme( (string) $extra['theme'] );
			self::$before[ 'theme:' . $extra['theme'] ] = $t->exists() ? (string) $t->get( 'Version' ) : '';
		}
		return $ok;
	}

	/** An install replaced a plugin or theme that was already there (an upload, or LivePull's Plugins tab). */
	public static function overwrote() {
		self::$replaced = true;
	}

	/** Plugins and themes installed, updated or replaced (WordPress's updater, automatic updates, uploads, LivePull's Plugins tab). */
	public static function installed( $upgrader, $extra ) {
		if ( ! is_array( $extra ) || empty( $extra['type'] ) || empty( $extra['action'] ) ) {
			return;
		}
		$update   = 'update' === $extra['action'];
		$replaced = ! $update && self::$replaced;
		self::$replaced = false;
		if ( 'plugin' === $extra['type'] ) {
			// Bulk updates list "plugins"; single and automatic updates name one "plugin".
			$files = $update ? ( isset( $extra['plugins'] ) ? (array) $extra['plugins'] : ( isset( $extra['plugin'] ) ? array( $extra['plugin'] ) : array() ) ) : array();
			if ( ! $update && is_object( $upgrader ) && method_exists( $upgrader, 'plugin_info' ) ) {
				$files = array_filter( array( $upgrader->plugin_info() ) );
			}
			wp_clean_plugins_cache( false );
			foreach ( $files as $file ) {
				$now = self::plugin_version( $file );
				$was = isset( self::$before[ 'plugin:' . $file ] ) ? self::$before[ 'plugin:' . $file ] : null;
				if ( $update && null !== $was && $was === $now ) {
					continue; // That update didn't happen (it failed, or there was nothing to do).
				}
				self::add( $update ? 'plg_upd' : ( $replaced ? 'plg_rep' : 'plg_add' ), 'plugin:' . $file, self::plugin_name( $file ), $now . ( null !== $was && '' !== $was ? "\x1f" . $was : '' ) );
			}
		} elseif ( 'theme' === $extra['type'] ) {
			$slugs = $update ? ( isset( $extra['themes'] ) ? (array) $extra['themes'] : ( isset( $extra['theme'] ) ? array( $extra['theme'] ) : array() ) ) : array();
			if ( ! $update && is_object( $upgrader ) && method_exists( $upgrader, 'theme_info' ) ) {
				$t     = $upgrader->theme_info();
				$slugs = $t ? array( $t->get_stylesheet() ) : array();
			}
			foreach ( $slugs as $slug ) {
				$t   = wp_get_theme( $slug );
				$now = $t->exists() ? (string) $t->get( 'Version' ) : '';
				$was = isset( self::$before[ 'theme:' . $slug ] ) ? self::$before[ 'theme:' . $slug ] : null;
				if ( $update && null !== $was && $was === $now ) {
					continue;
				}
				self::add( $update ? 'thm_upd' : ( $replaced ? 'thm_rep' : 'thm_add' ), 'theme:' . $slug, $t->exists() ? $t->get( 'Name' ) : $slug, $now . ( null !== $was && '' !== $was ? "\x1f" . $was : '' ) );
			}
		}
	}

	private static function plugin_name( $file ) {
		$path = WP_PLUGIN_DIR . '/' . $file;
		if ( LivePull_Plugins::valid_file( $file ) && file_exists( $path ) ) {
			if ( ! function_exists( 'get_plugin_data' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$d = get_plugin_data( $path, false, false );
			if ( ! empty( $d['Name'] ) ) {
				return wp_strip_all_tags( $d['Name'] );
			}
		}
		return '.' === dirname( $file ) ? basename( $file, '.php' ) : dirname( $file );
	}

	private static function plugin_version( $file ) {
		$path = WP_PLUGIN_DIR . '/' . $file;
		if ( ! LivePull_Plugins::valid_file( $file ) || ! file_exists( $path ) ) {
			return '';
		}
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$d = get_plugin_data( $path, false, false );
		return isset( $d['Version'] ) ? (string) $d['Version'] : '';
	}

	/* ---------------------------------------------------------------- Themes */

	public static function theme_switched( $name, $new_theme, $old_theme = null ) {
		self::add( 'thm_switch', 'theme:' . ( $new_theme instanceof WP_Theme ? $new_theme->get_stylesheet() : $name ), (string) $name, $old_theme instanceof WP_Theme ? $old_theme->get( 'Name' ) : '' );
	}

	public static function theme_deleted( $stylesheet, $deleted ) {
		if ( $deleted ) {
			self::add( 'thm_del', 'theme:' . $stylesheet, (string) $stylesheet );
		}
	}

	/* ------------------------------------------------------- Logins and users */

	/**
	 * Whether a person's logins and account changes are worth listing: people who can edit the
	 * site, not shop customers or members (their logins are personal data and only noise here).
	 */
	private static function watched( $user ) {
		$user = $user instanceof WP_User ? $user : get_userdata( (int) $user );
		$yes  = $user && ( user_can( $user, 'edit_posts' ) || user_can( $user, 'manage_options' ) );
		/**
		 * Whether to record this person's logins and account changes.
		 *
		 * @param bool    $yes  Default: people who can edit posts.
		 * @param WP_User $user The person.
		 */
		return (bool) apply_filters( 'livepull_activity_user', $yes, $user );
	}

	public static function login( $login, $user ) {
		if ( $user instanceof WP_User && self::watched( $user ) ) {
			self::add( 'login', 'user:' . $user->ID, $user->display_name, '', (int) $user->ID );
		}
	}

	/**
	 * Failed logins: one row per 10 minutes for the whole site, counting attempts, so an attack
	 * (however many names it tries) adds at most one row. A name is only kept if it's a real
	 * account here: what people type is often their password, typed into the wrong box.
	 */
	public static function login_failed( $username ) {
		global $wpdb;
		$name = (string) $username;
		$real = '' !== $name && ( username_exists( $name ) || ( is_email( $name ) && email_exists( $name ) ) );
		$user = $real ? ( is_email( $name ) ? get_user_by( 'email', $name ) : get_user_by( 'login', $name ) ) : null;
		$who  = $user ? $user->display_name : '';
		$row  = (int) get_transient( 'livepull_login_fail_row' );
		if ( $row ) {
			$quiet = $wpdb->suppress_errors( true );
			$old   = $wpdb->get_var( $wpdb->prepare( 'SELECT detail FROM %i WHERE id = %d AND source = %s', LivePull_Config::table(), $row, self::SOURCE ) );
			if ( null !== $old ) {
				$parts = explode( '|', (string) $old );
				$names = '' !== $parts[0] ? explode( ', ', $parts[0] ) : array();
				if ( '' !== $who && ! in_array( $who, $names, true ) && count( $names ) < 5 ) {
					$names[] = $who;
				}
				$count = ( isset( $parts[1] ) ? (int) $parts[1] : 1 ) + 1;
				$wpdb->update( LivePull_Config::table(), array( 'detail' => self::fit( implode( ', ', $names ) . '|' . $count ) ), array( 'id' => $row ), array( '%s' ), array( '%d' ) );
				$wpdb->suppress_errors( $quiet );
				return;
			}
			$wpdb->suppress_errors( $quiet );
		}
		$id = self::add( 'login_fail', 'login', $who, '1', 0 );
		if ( $id ) {
			set_transient( 'livepull_login_fail_row', $id, 10 * MINUTE_IN_SECONDS );
		}
	}

	public static function user_added( $user_id ) {
		$u = get_userdata( $user_id );
		if ( $u && self::watched( $u ) ) {
			self::add( 'user_add', 'user:' . $user_id, $u->display_name, implode( ', ', (array) $u->roles ) );
		}
	}

	public static function user_role( $user_id, $role, $old_roles ) {
		$u = get_userdata( $user_id );
		$was_editor = false;
		foreach ( (array) $old_roles as $r ) {
			$ro         = get_role( $r );
			$was_editor = $was_editor || ( $ro && $ro->has_cap( 'edit_posts' ) );
		}
		if ( $u && (array) $old_roles && array( $role ) !== array_values( (array) $old_roles ) && ( $was_editor || self::watched( $u ) ) ) {
			self::add( 'user_role', 'user:' . $user_id, $u->display_name, implode( ', ', (array) $old_roles ) . '>' . $role );
		}
	}

	public static function user_deleted( $user_id ) {
		$u = get_userdata( $user_id );
		if ( $u && ! self::watched( $u ) ) {
			return;
		}
		self::add( 'user_del', 'user:' . $user_id, $u ? $u->display_name : '#' . (int) $user_id );
	}

	/** Profile saved: only a changed email or password is worth noting (never the password itself). */
	public static function user_updated( $user_id, $old, $data = array() ) {
		$u = get_userdata( $user_id );
		if ( ! $u || ! $old instanceof WP_User || ! self::watched( $u ) ) {
			return;
		}
		$what = array();
		if ( $u->user_email !== $old->user_email ) {
			$what[] = 'email';
		}
		if ( $u->user_pass !== $old->user_pass ) {
			$what[] = 'password';
		}
		if ( $what ) {
			self::add( 'user_upd', 'user:' . $user_id, $u->display_name, implode( ',', $what ) );
		}
	}

	/* ------------------------------------------------------------- Settings */

	/** Which menu shows where (theme's menu locations): one row per location that changed. */
	public static function menu_locations( $name, $old, $new ) {
		if ( 0 !== strpos( (string) $name, 'theme_mods_' ) || LivePull_Logger::is_suspended() ) {
			return;
		}
		$a = is_array( $old ) && isset( $old['nav_menu_locations'] ) ? (array) $old['nav_menu_locations'] : array();
		$b = is_array( $new ) && isset( $new['nav_menu_locations'] ) ? (array) $new['nav_menu_locations'] : array();
		$where = get_registered_nav_menus();
		foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $loc ) {
			$was = isset( $a[ $loc ] ) ? (int) $a[ $loc ] : 0;
			$now = isset( $b[ $loc ] ) ? (int) $b[ $loc ] : 0;
			if ( $was === $now ) {
				continue;
			}
			$menu = function ( $id ) {
				$t = $id ? get_term( $id, 'nav_menu' ) : null;
				return $t && ! is_wp_error( $t ) ? $t->name : ( $id ? '#' . $id : '' );
			};
			// Old and new menu names, then the location and the old menu's ID (for Put back).
			self::add( 'menu_loc', 'menuloc:' . $loc, isset( $where[ $loc ] ) ? $where[ $loc ] : $loc, $menu( $was ) . "\x1f" . $menu( $now ) . "\x1f" . $loc . "\x1f" . $was . "\x1f" . ( $was ? (string) ( LivePull_Ids::for_term( $was, false ) ?: LivePull_Logger::deleted_term_sid( $was ) ) : '' ) );
		}
	}

	/** Customizer saved: which of its settings changed (by their Customizer names). */
	public static function customizer_saved( $manager ) {
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'unsanitized_post_values' ) ) {
			return;
		}
		$ids = array_keys( (array) $manager->unsanitized_post_values() );
		if ( $ids ) {
			self::add( 'customize', 'customizer', __( 'Customizer', 'livepull' ), implode( ', ', array_slice( $ids, 0, 15 ) ) . ( count( $ids ) > 15 ? ', …' : '' ) );
		}
	}

	public static function option_added( $name, $value ) {
		self::option_changed( $name, null, $value );
	}

	/**
	 * A setting changed. Only counted when a logged-in administrator made it (not a plugin
	 * updating its own records in the background), and never for caches, schedules or
	 * LivePull's own records. Several changes to one setting in a request make one row.
	 */
	public static function option_changed( $name, $old, $new ) {
		if ( ! self::interesting_option( (string) $name ) || ! is_user_logged_in() || ! current_user_can( 'manage_options' ) || wp_doing_cron() || LivePull_Logger::is_suspended() ) {
			return;
		}
		if ( isset( self::$settings[ $name ] ) ) {
			self::$settings[ $name ][1] = $new;
			return;
		}
		self::$settings[ $name ] = array( $old, $new );
	}

	/** Write this request's setting changes (once, at the end, with the first old and last new value). */
	public static function flush_settings() {
		foreach ( self::$settings as $name => $pair ) {
			if ( maybe_serialize( $pair[0] ) === maybe_serialize( $pair[1] ) ) {
				continue; // Changed and changed back.
			}
			self::add( 'setting', 'option:' . $name, $name, self::value_text( $name, $pair[0] ) . "\x1f" . self::value_text( $name, $pair[1] ) );
		}
		self::$settings = array();
	}

	private static function interesting_option( $name ) {
		if ( '' === $name || preg_match( '/^(_site)?_transient_|^livepull_|^_|cron$|^rewrite_rules$|^active_plugins$|^recently_activated$|^recently_edited$|^uninstall_plugins$|^theme_switched|^auto_updater|^db_upgraded$|^can_compress_scripts$|^finished_|^fresh_site$|^widget_|^sidebars_widgets$|_version$|_db_version$|_last_|_lock$|_cache$|_count$|_queue$|_log$|_notices?$|_dismissed|_activation|_installed$|^theme_mods_/', $name ) ) {
			return false; // Caches, schedules, bookkeeping, and things recorded as their own event.
		}
		// Only real settings: WordPress's own and those plugins register as settings (the ones on
		// settings screens). Plugins' private records (usage data, states) aren't registered.
		global $allowed_options;
		$known = array_key_exists( $name, get_registered_settings() );
		if ( ! $known && is_array( $allowed_options ) ) {
			foreach ( $allowed_options as $group ) {
				if ( in_array( $name, (array) $group, true ) ) {
					$known = true;
					break;
				}
			}
		}
		/**
		 * Whether a changed option counts as a setting change in the change log.
		 *
		 * @param bool   $known Registered as a setting.
		 * @param string $name  Option name.
		 */
		return (bool) apply_filters( 'livepull_activity_option', $known, $name );
	}

	/** A setting's value for the log: short text, or just "(hidden)" for anything secret-looking. */
	private static function value_text( $name, $value ) {
		if ( null === $value ) {
			return '';
		}
		if ( LivePull_Config::option_secret( $name ) || preg_match( '/pass|pwd|secret|key|token|salt|licen[cs]e|auth|api|credential|private|nonce|webhook|dsn|smtp|_sk$|^sk_/i', $name ) ) {
			return '(hidden)';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'on' : 'off';
		}
		if ( ! is_scalar( $value ) ) {
			return '(list)';
		}
		$v = trim( (string) $value );
		if ( is_serialized( $v ) || ( '' !== $v && in_array( $v[0], array( '{', '[' ), true ) && null !== json_decode( $v ) ) ) {
			return '(list)';
		}
		// Something that looks like a key or token, whatever the setting is called.
		if ( preg_match( '/^(sk|pk|rk|ghp|gho|xox[abp]|AKIA|AIza|SG\.)[A-Za-z0-9_.-]{8,}/', $v ) || preg_match( '/^[A-Za-z0-9_\-+\/=.]{24,}$/', $v ) ) {
			return '(hidden)';
		}
		$v = LivePull_Config::scrub( wp_strip_all_tags( $v ) ); // Addresses with query strings (which may carry keys) are cut short.
		return function_exists( 'mb_strimwidth' ) ? mb_strimwidth( $v, 0, 60, '…', 'UTF-8' ) : substr( $v, 0, 60 );
	}

	/* ---------------------------------------------------------------- Storage */

	/**
	 * Add an event row.
	 *
	 * @param string   $kind    What happened (plugin_on, setting…).
	 * @param string   $subject Stable key for what it happened to (plugin:file, option:hash…).
	 * @param string   $name    What it's called (plugin name, setting name, person).
	 * @param string   $extra   Version, roles, or old/new values.
	 * @param int|null $user    Who did it (default: whoever is logged in).
	 * @return int The new row's ID (0 if it couldn't be written).
	 */
	public static function add( $kind, $subject, $name, $extra = '', $user = null ) {
		global $wpdb;
		$detail = self::fit( str_replace( '|', '/', (string) $name ) . '|' . str_replace( '|', '/', (string) $extra ) );
		$quiet  = $wpdb->suppress_errors( true );
		$row    = array(
			'object_type' => 'event',
			'sync_id'     => md5( (string) $subject ),
			'object_id'   => 0,
			'action'      => substr( (string) $kind, 0, 10 ),
			'source'      => self::SOURCE,
			'user_id'     => null === $user ? (int) get_current_user_id() : (int) $user,
			'created_at'  => current_time( 'mysql', true ),
			'detail'      => $detail,
		);
		$fmt = array( '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s' );
		$ok  = $wpdb->insert( LivePull_Config::table(), $row, $fmt );
		if ( false === $ok && false !== stripos( (string) $wpdb->last_error, 'Unknown column' ) ) {
			LivePull_Config::install( false ); // A table from an older LivePull: bring it up to date once.
			$ok = $wpdb->insert( LivePull_Config::table(), $row, $fmt );
		}
		$id = false === $ok ? 0 : (int) $wpdb->insert_id;
		if ( $id && 1 === wp_rand( 1, 100 ) ) {
			// Now and then, drop old activity (local sites don't run live's daily clean-up).
			$days = defined( 'LIVEPULL_LOG_DAYS' ) ? max( 7, (int) LIVEPULL_LOG_DAYS ) : 180;
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source = %s AND created_at < %s', LivePull_Config::table(), self::SOURCE, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		}
		$wpdb->suppress_errors( $quiet );
		return $id;
	}

	/** Cut to fit the detail column without breaking a character. */
	private static function fit( $text ) {
		return strlen( $text ) > LivePull_Logger::DETAIL_MAX ? LivePull_Logger::cut( $text, LivePull_Logger::DETAIL_MAX - 3 ) . '...' : $text;
	}

	/* --------------------------------------------------------------- Showing */

	/**
	 * An event row in words: [ item, change ].
	 *
	 * @param object $r Log row (action, detail).
	 * @return string[]
	 */
	public static function describe( $r ) {
		$p     = explode( '|', (string) $r->detail, 2 );
		$name  = $p[0];
		$extra = isset( $p[1] ) ? $p[1] : '';
		switch ( (string) $r->action ) {
			case 'plg_on':
				return array( self::q( __( 'plugin', 'livepull' ), $name ), __( 'switched on', 'livepull' ) );
			case 'plg_off':
				return array( self::q( __( 'plugin', 'livepull' ), $name ), __( 'switched off', 'livepull' ) );
			case 'plg_add':
			case 'plg_upd':
			case 'plg_rep':
			case 'thm_add':
			case 'thm_upd':
			case 'thm_rep':
				$v    = explode( "\x1f", $extra, 2 );
				$what = 'p' === $r->action[0] ? __( 'plugin', 'livepull' ) : __( 'theme', 'livepull' );
				$kind = substr( (string) $r->action, 4 );
				$now  = $v[0];
				$was  = isset( $v[1] ) ? $v[1] : '';
				if ( 'add' === $kind ) {
					/* translators: %s: version */
					$text = '' !== $now ? sprintf( __( 'installed (version %s)', 'livepull' ), $now ) : __( 'installed', 'livepull' );
				} elseif ( 'rep' === $kind ) {
					/* translators: 1: new version, 2: old version */
					$text = '' !== $was ? sprintf( __( 'replaced with version %1$s (was %2$s)', 'livepull' ), $now, $was ) : sprintf( /* translators: %s: version */ __( 'replaced with version %s', 'livepull' ), $now );
				} else {
					/* translators: 1: new version, 2: old version */
					$text = '' !== $was ? sprintf( __( 'updated from version %2$s to %1$s', 'livepull' ), $now, $was ) : sprintf( /* translators: %s: version */ __( 'updated to version %s', 'livepull' ), $now );
				}
				return array( self::q( $what, $name ), $text );
			case 'plg_del':
				return array( self::q( __( 'plugin', 'livepull' ), $name ), __( 'deleted', 'livepull' ) );
			case 'thm_switch':
				/* translators: %s: previous theme */
				return array( self::q( __( 'theme', 'livepull' ), $name ), '' !== $extra ? sprintf( __( 'made the active theme (was %s)', 'livepull' ), $extra ) : __( 'made the active theme', 'livepull' ) );
			case 'thm_del':
				return array( self::q( __( 'theme', 'livepull' ), $name ), __( 'deleted', 'livepull' ) );
			case 'login':
				return array( __( 'login', 'livepull' ), __( 'logged in', 'livepull' ) );
			case 'login_fail':
				$n = max( 1, (int) $extra );
				if ( '' === $name ) {
					/* translators: %d: number of failed attempts */
					return array( __( 'login', 'livepull' ), sprintf( _n( 'failed login (%d attempt in 10 minutes, no real account named)', 'failed logins (%d attempts in 10 minutes, no real account named)', $n, 'livepull' ), $n ) );
				}
				/* translators: 1: accounts tried, 2: number of attempts */
				return array( __( 'login', 'livepull' ), sprintf( _n( 'failed login as %1$s (%2$d attempt in 10 minutes)', 'failed logins as %1$s (%2$d attempts in 10 minutes)', $n, 'livepull' ), $name, $n ) );
			case 'user_add':
				/* translators: %s: role */
				return array( self::q( __( 'user', 'livepull' ), $name ), '' !== $extra ? sprintf( __( 'added as %s', 'livepull' ), $extra ) : __( 'added', 'livepull' ) );
			case 'user_role':
				$roles = explode( '>', $extra, 2 );
				/* translators: 1: old role, 2: new role */
				return array( self::q( __( 'user', 'livepull' ), $name ), sprintf( __( 'role changed: %1$s → %2$s', 'livepull' ), $roles[0], isset( $roles[1] ) ? $roles[1] : '' ) );
			case 'user_del':
				return array( self::q( __( 'user', 'livepull' ), $name ), __( 'deleted', 'livepull' ) );
			case 'user_upd':
				$bits = array_intersect_key( array( 'email' => __( 'email changed', 'livepull' ), 'password' => __( 'password changed', 'livepull' ) ), array_flip( explode( ',', $extra ) ) );
				return array( self::q( __( 'user', 'livepull' ), $name ), implode( ', ', $bits ) );
			case 'menu_loc':
				$v = explode( "\x1f", $extra );
				$was = '' !== $v[0] ? $v[0] : __( 'no menu', 'livepull' );
				$now = isset( $v[1] ) && '' !== $v[1] ? $v[1] : __( 'no menu', 'livepull' );
				/* translators: 1: menu shown before, 2: menu shown now */
				return array( self::q( __( 'menu location', 'livepull' ), $name ), sprintf( __( 'now shows "%2$s" (was "%1$s")', 'livepull' ), $was, $now ) );
			case 'customize':
				/* translators: %s: list of Customizer settings */
				return array( __( 'Customizer', 'livepull' ), sprintf( __( 'saved: %s', 'livepull' ), $extra ) );
			case 'setting':
				$v = explode( "\x1f", $extra, 2 );
				$old = $v[0];
				$new = isset( $v[1] ) ? $v[1] : '';
				if ( '' === $old ) {
					/* translators: %s: new value */
					$text = '' !== $new ? sprintf( __( 'set to "%s"', 'livepull' ), $new ) : __( 'added', 'livepull' );
				} elseif ( '(list)' === $new || '(hidden)' === $new ) {
					$text = __( 'changed', 'livepull' );
				} else {
					/* translators: 1: old value, 2: new value */
					$text = sprintf( __( 'changed: "%1$s" → "%2$s"', 'livepull' ), $old, $new );
				}
				return array( self::q( __( 'setting', 'livepull' ), self::setting_label( $name ) ), $text );
		}
		return array( (string) $name, (string) $r->action );
	}

	private static function q( $what, $name ) {
		return $what . ' "' . $name . '"';
	}

	/** WordPress's own settings by the name its screens use; anything else by its option name. */
	private static function setting_label( $name ) {
		$known = array(
			'blogname'           => __( 'Site title', 'livepull' ),
			'blogdescription'    => __( 'Tagline', 'livepull' ),
			'admin_email'        => __( 'Administration email', 'livepull' ),
			'new_admin_email'    => __( 'Administration email (waiting for confirmation)', 'livepull' ),
			'siteurl'            => __( 'WordPress address', 'livepull' ),
			'home'               => __( 'Site address', 'livepull' ),
			'users_can_register' => __( 'Anyone can register', 'livepull' ),
			'default_role'       => __( 'New user role', 'livepull' ),
			'timezone_string'    => __( 'Timezone', 'livepull' ),
			'date_format'        => __( 'Date format', 'livepull' ),
			'time_format'        => __( 'Time format', 'livepull' ),
			'show_on_front'      => __( 'Homepage displays', 'livepull' ),
			'page_on_front'      => __( 'Homepage', 'livepull' ),
			'page_for_posts'     => __( 'Posts page', 'livepull' ),
			'posts_per_page'     => __( 'Posts per page', 'livepull' ),
			'blog_public'        => __( 'Search engine visibility', 'livepull' ),
			'permalink_structure' => __( 'Permalinks', 'livepull' ),
			'default_comment_status' => __( 'Allow comments on new posts', 'livepull' ),
			'comment_moderation' => __( 'Comments must be approved', 'livepull' ),
			'WPLANG'             => __( 'Site language', 'livepull' ),
			'site_icon'          => __( 'Site icon', 'livepull' ),
		);
		return isset( $known[ $name ] ) ? $known[ $name ] : $name;
	}
}
