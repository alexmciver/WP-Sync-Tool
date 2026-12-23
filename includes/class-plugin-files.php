<?php
/**
 * Sends plugin files from live, for plugins that aren't on WordPress.org.
 *
 * Needs https (or two local sites) and an admin's approval on live. Not included in the
 * WordPress.org build.
 *
 * @package LivePull
 */

defined( 'ABSPATH' ) || exit;

final class LivePull_Plugin_Files {

	/** Option on live holding the current plugin-files grant (hash + expiry). */
	const GRANT = 'livepull_allow_plugin_files';

	/* ================================================================ Live side */

	/**
	 * GET /plugin-zip: send one plugin as a zip. Needs a plugin-files grant.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return WP_Error|void Sends the file and exits.
	 */
	public static function rest_zip( WP_REST_Request $r ) {
		if ( ! self::allowed() ) {
			return new WP_Error(
				'livepull_plugin_files_off',
				__( 'Sending plugin files is switched off on live (LIVEPULL_ALLOW_PLUGIN_FILES in its wp-config.php).', 'livepull' ),
				array( 'status' => 403 )
			);
		}
		if ( ! self::accept_grant( (string) $r->get_header( 'x-livepull-plugin-files' ) ) ) {
			return new WP_Error(
				'livepull_plugin_grant',
				__( 'Sending plugin files needs approval on live. Start again from the Plugins tab on your local site.', 'livepull' ),
				array( 'status' => 403 )
			);
		}
		$file = (string) $r['plugin'];
		$all  = LivePull_Plugins::installed();
		if ( ! LivePull_Plugins::valid_file( $file )
			|| ! isset( $all[ $file ] )
			|| ( LivePull_Plugins::is_mu( $file ) && LivePull_Plugins::host_mu( $file ) ) ) {
			return new WP_Error( 'livepull_plugin_unknown', __( 'That plugin isn\'t installed on live.', 'livepull' ), array( 'status' => 404 ) );
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error(
				'livepull_plugin_zip',
				__( 'The live server can\'t make zip files (its PHP has no zip extension).', 'livepull' ),
				array( 'status' => 500 )
			);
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
	 * Files to leave out of the zip: version control, logs, dumps, backups, keys, and
	 * anything but PHP in a data folder.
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
			$skip = $dirs && in_array(
				$dirs[0],
				array(
					'backup', 'backups', 'cache', 'caches', 'log', 'logs', 'tmp', 'temp', 'export', 'exports',
					'storage', 'uploads',
				),
				true
			);
		}
		return (bool) apply_filters( 'livepull_plugin_file_left_out', $skip, $rel );
	}

	/** Whether this site sends plugin files at all (wp-config.php can switch it off). */
	public static function allowed() {
		return ! defined( 'LIVEPULL_ALLOW_PLUGIN_FILES' ) || (bool) LIVEPULL_ALLOW_PLUGIN_FILES;
	}

	/**
	 * Issue a one-hour grant and return its code.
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
	 * Is this the current grant?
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
	 * Download one plugin from live to $dest.
	 *
	 * @param string $file  Plugin file.
	 * @param string $name  Plugin name (for messages).
	 * @param string $grant Plugin-files grant from live.
	 * @param string $dest  Where to save the zip.
	 * @return true|WP_Error
	 */
	public static function fetch( $file, $name, $grant, $dest ) {
		if ( '' === (string) $grant ) {
			return new WP_Error(
				'livepull_plugin_needs_approval',
				/* translators: %s: plugin name */
				sprintf( __( '%s has to come from live\'s own files, which needs approval on live first.', 'livepull' ), $name )
			);
		}
		$remote = LivePull_Config::remote();
		if ( 'https' !== strtolower( (string) wp_parse_url( $remote, PHP_URL_SCHEME ) ) && ! LivePull_Client::local_host( $remote ) ) {
			return new WP_Error(
				'livepull_plugin_https',
				__( 'Plugin code is only taken from live over a secure (https) connection. Connect to live\'s https address, or update this plugin by hand.', 'livepull' )
			);
		}
		if ( defined( 'LIVEPULL_SSL_VERIFY' ) && ! LIVEPULL_SSL_VERIFY && ! LivePull_Client::local_host( $remote ) ) {
			return new WP_Error(
				'livepull_plugin_https',
				__( 'Plugin code isn\'t taken from live while certificate checks are off (LIVEPULL_SSL_VERIFY in wp-config.php). Update this plugin by hand.', 'livepull' )
			);
		}
		return LivePull_Puller::client()->with_header( 'X-LivePull-Plugin-Files', (string) $grant )->get_file( 'plugin-zip', array( 'plugin' => $file ), $dest );
	}
}
