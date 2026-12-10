<?php
/**
 * Plugin files from live: for plugins that don't come from WordPress.org (premium, custom, or a
 * version WordPress.org no longer has), staging can take live's own copy of the plugin, after an
 * administrator approves it on live with one click. Only over https (or between sites on this
 * computer), and only with LivePull's connection key plus that approval.
 *
 * Not part of the WordPress.org edition (the build leaves this file out): there, such plugins are
 * listed but have to be updated by hand.
 *
 * @package LivePull
 */

defined( 'ABSPATH' ) || exit;

final class LivePull_Plugin_Files {

	/** Option on live holding the current plugin-files grant (hash + expiry). */
	const GRANT = 'livepull_allow_plugin_files';

	/* ================================================================ Live side */

	/**
	 * GET /plugin-zip: one plugin's files as a zip, streamed to the asking site. Needs the
	 * connection key and a plugin-files grant (approved by an administrator on live).
	 *
	 * @param WP_REST_Request $r Request.
	 * @return WP_Error|void Sends the file and exits.
	 */
	public static function rest_zip( WP_REST_Request $r ) {
		if ( ! self::allowed() ) {
			return new WP_Error( 'livepull_plugin_files_off', 'Sending plugin files is switched off on live (LIVEPULL_ALLOW_PLUGIN_FILES in its wp-config.php).', array( 'status' => 403 ) );
		}
		if ( ! self::accept_grant( (string) $r->get_header( 'x-livepull-plugin-files' ) ) ) {
			return new WP_Error( 'livepull_plugin_grant', 'Sending plugin files needs approval on live. Start again from the Plugins tab on your local site.', array( 'status' => 403 ) );
		}
		$file = (string) $r['plugin'];
		$all  = LivePull_Plugins::installed();
		if ( ! LivePull_Plugins::valid_file( $file ) || ! isset( $all[ $file ] ) || ( LivePull_Plugins::is_mu( $file ) && LivePull_Plugins::host_mu( $file ) ) ) {
			return new WP_Error( 'livepull_plugin_unknown', 'That plugin isn\'t installed on live.', array( 'status' => 404 ) );
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'livepull_plugin_zip', 'The live server can\'t make zip files (its PHP has no zip extension).', array( 'status' => 500 ) );
		}
		$out_dir = LivePull_Config::work_dir( 'plugin-out' );
		foreach ( (array) glob( $out_dir . '/*.zip' ) as $old ) {
			if ( is_string( $old ) && filemtime( $old ) < time() - HOUR_IN_SECONDS ) {
				wp_delete_file( $old ); // Left behind by a download that was cut off.
			}
		}
		$zip_path = $out_dir . '/' . wp_generate_password( 20, false ) . '.zip';
		register_shutdown_function(
			function () use ( $zip_path ) {
				if ( file_exists( $zip_path ) ) {
					wp_delete_file( $zip_path );
				}
			}
		);
		ignore_user_abort( true ); // Finish (and delete the zip) even if the other site hangs up.
		if ( function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			set_time_limit( 300 );
		}
		$made = LivePull_Plugins::zip_plugin( $file, $zip_path, array( __CLASS__, 'left_out' ) );
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean(); // Stream the file, never hold it in another plugin's output buffer.
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Length: ' . filesize( $zip_path ) );
		header( 'X-LivePull-Plugin: ' . rawurlencode( $file ) );
		readfile( $zip_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams the zip built above.
		wp_delete_file( $zip_path );
		exit;
	}

	/**
	 * Files never sent with a plugin. Code (.php) is always sent, so the plugin works; what's left
	 * out is version control, dependencies being built, and files that hold data or secrets rather
	 * than code: logs, database dumps, site backups, .env and key files, and anything other than
	 * PHP in a data folder at the top of the plugin (backups, cache, logs, tmp, exports, storage,
	 * uploads), where some plugins keep exports and backups.
	 *
	 * @param string $rel Path inside the plugin folder.
	 * @return bool
	 */
	public static function left_out( $rel ) {
		$rel   = str_replace( '\\', '/', (string) $rel );
		$low   = strtolower( $rel );
		$parts = explode( '/', $low );
		$name  = end( $parts );
		$dirs  = array_slice( $parts, 0, -1 );
		if ( array_intersect( $dirs, array( '.git', '.svn', '.hg', 'node_modules' ) ) || in_array( $name, array( '.git', '.gitmodules' ), true ) ) {
			$skip = true;
		} elseif ( '.php' === substr( $name, -4 ) ) {
			$skip = false;
		} elseif ( '.env' === $name || 0 === strpos( $name, '.env.' ) || in_array( $name, array( 'error_log', 'debug.log' ), true ) ) {
			$skip = true;
		} elseif ( preg_match( '/\.(log|sql|sql\.gz|sql\.zip|wpress|dump|bak|pem|key|p12|pfx)$/', $name ) ) {
			$skip = true;
		} else {
			$skip = $dirs && in_array( $dirs[0], array( 'backup', 'backups', 'cache', 'caches', 'log', 'logs', 'tmp', 'temp', 'export', 'exports', 'storage', 'uploads' ), true );
		}
		return (bool) apply_filters( 'livepull_plugin_file_left_out', $skip, $rel );
	}

	/** Whether this site sends plugin files at all (wp-config.php can switch it off). */
	public static function allowed() {
		return ! defined( 'LIVEPULL_ALLOW_PLUGIN_FILES' ) || (bool) LIVEPULL_ALLOW_PLUGIN_FILES;
	}

	/**
	 * Issue a one-hour plugin-files grant (after an administrator approved it) and return its code.
	 *
	 * @return string
	 */
	public static function grant() {
		$token = wp_generate_password( 40, false );
		update_option( self::GRANT, array( 'hash' => hash( 'sha256', $token ), 'expires' => time() + HOUR_IN_SECONDS ), false );
		return $token;
	}

	/** Stop accepting the current plugin-files grant. */
	public static function revoke() {
		delete_option( self::GRANT );
	}

	/**
	 * Whether this is the current, unexpired plugin-files grant.
	 *
	 * @param string $token Code sent by the asking site.
	 * @return bool
	 */
	public static function accept_grant( $token ) {
		$v     = get_option( self::GRANT );
		$token = preg_replace( '/\s+/', '', (string) $token );
		return is_array( $v ) && ! empty( $v['hash'] ) && (int) $v['expires'] > time() && '' !== $token
			&& hash_equals( (string) $v['hash'], hash( 'sha256', $token ) );
	}

	/* ============================================================ Local side */

	/**
	 * Download live's copy of one plugin to $dest.
	 *
	 * @param string $file  Plugin file.
	 * @param string $name  Plugin name (for messages).
	 * @param string $grant Plugin-files grant from live.
	 * @param string $dest  Where to save the zip.
	 * @return true|WP_Error
	 */
	public static function fetch( $file, $name, $grant, $dest ) {
		if ( '' === (string) $grant ) {
			/* translators: %s: plugin name */
			return new WP_Error( 'livepull_plugin_needs_approval', sprintf( __( '%s has to come from live\'s own files, which needs approval on live first.', 'livepull' ), $name ) );
		}
		$remote = LivePull_Config::remote();
		if ( 'https' !== strtolower( (string) wp_parse_url( $remote, PHP_URL_SCHEME ) ) && ! LivePull_Client::local_host( $remote ) ) {
			return new WP_Error( 'livepull_plugin_https', __( 'Plugin code is only taken from live over a secure (https) connection. Connect to live\'s https address, or update this plugin by hand.', 'livepull' ) );
		}
		if ( defined( 'LIVEPULL_SSL_VERIFY' ) && ! LIVEPULL_SSL_VERIFY && ! LivePull_Client::local_host( $remote ) ) {
			return new WP_Error( 'livepull_plugin_https', __( 'Plugin code isn\'t taken from live while certificate checks are off (LIVEPULL_SSL_VERIFY in wp-config.php). Update this plugin by hand.', 'livepull' ) );
		}
		return LivePull_Puller::client()->with_header( 'X-LivePull-Plugin-Files', (string) $grant )->get_file( 'plugin-zip', array( 'plugin' => $file ), $dest );
	}
}
