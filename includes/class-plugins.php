<?php
/**
 * Plugins: see which plugins differ from live, and bring the chosen ones in line.
 *
 * Live lists its plugins and versions. The local/staging site compares them with its own and,
 * for the plugins you tick, installs live's exact version:
 * - plugins from WordPress.org are downloaded from WordPress.org at that version;
 * - anything else (premium, custom, or a version WordPress.org no longer has) comes from live's
 *   own files (LivePull_Plugin_Files, not in the WordPress.org edition), which needs one click to
 *   approve on live, and only over https (or between sites on this computer).
 * Every download is checked before it's installed: it must unpack to that plugin's own folder
 * and be the plugin live has (same name and version). The version here is zipped into LivePull's
 * backups first. LivePull itself, and plugins kept in Git here, are never touched.
 *
 * @package LivePull
 */

defined( 'ABSPATH' ) || exit;

class LivePull_Plugins {

	/** Backups kept per plugin (older ones are removed). */
	const KEEP_BACKUPS = 5;

	/* ================================================================ Live side */

	/**
	 * GET /plugins: live's plugins, versions and whether each is switched on.
	 *
	 * @return array
	 */
	public static function rest_list() {
		$out = array();
		foreach ( self::installed( true ) as $file => $p ) {
			unset( $p['git'] ); // Only matters on the site doing the installing.
			$out[ $file ] = $p;
		}
		return array( 'plugins' => $out );
	}

	/**
	 * This site's plugins (never LivePull itself), keyed by plugin file. Must-use plugins and
	 * drop-ins aren't included (WordPress lists them separately).
	 *
	 * @param bool $with_source Also work out which come from WordPress.org (live side).
	 * @return array
	 */
	public static function installed( $with_source = false ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$updates = $with_source ? get_site_transient( 'update_plugins' ) : null;
		$out     = array();
		foreach ( get_plugins() as $file => $d ) {
			if ( isset( $d['TextDomain'] ) && 'livepull' === $d['TextDomain'] ) {
				continue;
			}
			$row = array(
				'file'    => (string) $file,
				'name'    => isset( $d['Name'] ) ? wp_strip_all_tags( (string) $d['Name'] ) : (string) $file,
				'version' => isset( $d['Version'] ) ? (string) $d['Version'] : '',
				'active'  => is_plugin_active( $file ),
				'git'     => self::in_git( $file ),
			);
			if ( $with_source ) {
				$row['org_slug'] = self::org_slug( $file, $d, $updates );
			}
			$out[ $file ] = $row;
		}
		return $out;
	}

	/**
	 * The WordPress.org slug of a plugin, if WordPress's own update check says it comes from there.
	 *
	 * @param string $file    Plugin file.
	 * @param array  $data    Plugin header data.
	 * @param mixed  $updates The update_plugins site transient.
	 * @return string|null
	 */
	private static function org_slug( $file, array $data, $updates ) {
		$uri = isset( $data['UpdateURI'] ) ? (string) $data['UpdateURI'] : '';
		if ( '' !== $uri && false === strpos( $uri, 'wordpress.org' ) && false === strpos( $uri, 'w.org' ) ) {
			return null; // Updates come from somewhere else.
		}
		if ( ! is_object( $updates ) ) {
			return null;
		}
		foreach ( array( 'response', 'no_update' ) as $k ) {
			if ( empty( $updates->$k ) || ! is_array( $updates->$k ) || ! isset( $updates->{$k}[ $file ] ) ) {
				continue;
			}
			$u    = (object) $updates->{$k}[ $file ];
			$from = ( isset( $u->url ) ? (string) $u->url : '' ) . ' ' . ( isset( $u->package ) ? (string) $u->package : '' ) . ' ' . ( isset( $u->id ) ? (string) $u->id : '' );
			if ( ! empty( $u->slug ) && preg_match( '/^[a-z0-9-]+$/', (string) $u->slug ) && ( false !== strpos( $from, 'wordpress.org' ) || false !== strpos( $from, 'w.org' ) ) ) {
				return (string) $u->slug;
			}
		}
		return null;
	}

	/**
	 * Whether a plugin's files are kept in Git on this site: its own folder is a Git working copy,
	 * or a folder above it (wp-content, or the whole site, up to the folder that holds WordPress)
	 * is one that doesn't ignore the plugin in its .gitignore. Overwriting tracked files would
	 * leave Git out of step.
	 *
	 * @param string $file Plugin file.
	 * @return bool
	 */
	private static function in_git( $file ) {
		$root = wp_normalize_path( WP_PLUGIN_DIR );
		$path = $root . '/' . ( '.' === dirname( $file ) ? $file : dirname( $file ) );
		$git  = '.' !== dirname( $file ) && file_exists( $path . '/.git' );
		if ( ! $git ) {
			$repo = self::repo_above( $root );
			$git  = '' !== $repo && ! self::git_ignores( $repo, substr( $path, strlen( $repo ) + 1 ) );
		}
		/**
		 * Whether to treat a plugin as kept in Git (LivePull then leaves it alone).
		 *
		 * @param bool   $git  Found a Git working copy that tracks the plugin.
		 * @param string $file Plugin file.
		 */
		return (bool) apply_filters( 'livepull_plugin_in_git', $git, $file );
	}

	/**
	 * The nearest folder at or above $dir, up to the one holding WordPress, that is a Git working copy.
	 *
	 * @param string $dir Folder to start from.
	 * @return string Folder, or ''.
	 */
	private static function repo_above( $dir ) {
		static $found = array();
		if ( isset( $found[ $dir ] ) ) {
			return $found[ $dir ];
		}
		$stop          = wp_normalize_path( dirname( untrailingslashit( ABSPATH ) ) );
		$found[ $dir ] = '';
		for ( $d = $dir; strlen( $d ) >= strlen( $stop ); $d = dirname( $d ) ) {
			if ( file_exists( $d . '/.git' ) ) {
				$found[ $dir ] = $d;
				break;
			}
			if ( dirname( $d ) === $d ) {
				break;
			}
		}
		return $found[ $dir ];
	}

	/**
	 * Whether the repository's top-level .gitignore leaves out this path (simple folder and file
	 * patterns, including "!" exceptions; anything with other wildcards counts as no match).
	 *
	 * @param string $repo Repository folder.
	 * @param string $rel  Path inside it.
	 * @return bool
	 */
	private static function git_ignores( $repo, $rel ) {
		$ignore = $repo . '/.gitignore';
		if ( ! is_readable( $ignore ) ) {
			return false;
		}
		$parts   = explode( '/', $rel );
		$ignored = false;
		foreach ( (array) file( $ignore, FILE_IGNORE_NEW_LINES ) as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			$neg = '!' === $line[0];
			$pat = preg_replace( '#(/\*\*?|/)+$#', '', ltrim( $neg ? substr( $line, 1 ) : $line, '/' ) );
			if ( '' === $pat || preg_match( '/[*?\[]/', $pat ) ) {
				continue;
			}
			$hit = false === strpos( $pat, '/' )
				? in_array( $pat, $parts, true )
				: ( $rel === $pat || 0 === strpos( $rel, $pat . '/' ) );
			if ( $hit ) {
				$ignored = ! $neg;
			}
		}
		return $ignored;
	}

	/** Whether this copy of LivePull can take plugin files from live (not the WordPress.org edition). */
	public static function files_from_live() {
		return class_exists( 'LivePull_Plugin_Files', false );
	}

	/**
	 * Zip one installed plugin (its folder, or its single file) so it unpacks as WordPress expects.
	 *
	 * @param string        $file     Plugin file, relative to the plugins folder.
	 * @param string        $zip_path Where to write the zip.
	 * @param callable|null $skip     Leave out files this says yes to (null: everything, a backup).
	 * @return true|WP_Error
	 */
	public static function zip_plugin( $file, $zip_path, $skip = null ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'livepull_plugin_zip', __( 'This server can\'t make zip files (its PHP has no zip extension). Ask your host to add it.', 'livepull' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'livepull_plugin_zip', __( 'Couldn\'t create a zip of the plugin.', 'livepull' ) );
		}
		$root = wp_normalize_path( WP_PLUGIN_DIR );
		if ( '.' === dirname( $file ) ) {
			$zip->addFile( $root . '/' . $file, basename( $file ) );
		} else {
			$folder = dirname( $file );
			$base   = $root . '/' . $folder;
			$it     = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( ! $f->isFile() || $f->isLink() ) {
					continue;
				}
				$rel = substr( wp_normalize_path( $f->getPathname() ), strlen( $base ) + 1 );
				if ( $skip && call_user_func( $skip, $rel ) ) {
					continue;
				}
				$zip->addFile( $f->getPathname(), $folder . '/' . $rel );
			}
		}
		if ( ! $zip->close() ) {
			return new WP_Error( 'livepull_plugin_zip', __( 'Couldn\'t finish the zip of the plugin.', 'livepull' ) );
		}
		return true;
	}

	/* ============================================================ Local side */

	/**
	 * Compare this site's plugins with live's.
	 *
	 * @return array|WP_Error Rows: file, name, here (version or ''), live (version), live_active,
	 *                        active_here, source ('org' or 'live'), org_slug, state ('differs' or
	 *                        'missing'), newer_here (live's would be a downgrade), git (a Git working
	 *                        copy here: not updated), blocked (why it can't be updated, or '').
	 */
	public static function compare() {
		$res = LivePull_Puller::client()->get( 'plugins' );
		if ( is_wp_error( $res ) ) {
			if ( 'livepull_http_404' === $res->get_error_code() ) {
				return new WP_Error( 'livepull_plugins_old', __( 'Live has a LivePull older than 1.6.0, which can\'t list its plugins. Update LivePull on live first.', 'livepull' ) );
			}
			return $res;
		}
		$here = self::installed();
		$rows = array();
		foreach ( isset( $res['plugins'] ) && is_array( $res['plugins'] ) ? $res['plugins'] : array() as $p ) {
			if ( ! is_array( $p ) || empty( $p['file'] ) || ! is_string( $p['file'] ) || ! self::valid_file( $p['file'] ) ) {
				continue;
			}
			$file = $p['file'];
			$mine = isset( $here[ $file ] ) ? $here[ $file ] : null;
			$ver  = isset( $p['version'] ) ? (string) $p['version'] : '';
			if ( $mine && $mine['version'] === $ver ) {
				continue; // Same version: nothing to do.
			}
			$slug   = isset( $p['org_slug'] ) && is_string( $p['org_slug'] ) && preg_match( '/^[a-z0-9-]+$/', $p['org_slug'] ) ? $p['org_slug'] : '';
			$source = $slug && '.' !== dirname( $file ) && dirname( $file ) === $slug ? 'org' : 'live';
			$rows[] = array(
				'file'        => $file,
				'name'        => isset( $p['name'] ) ? wp_strip_all_tags( (string) $p['name'] ) : $file,
				'here'        => $mine ? $mine['version'] : '',
				'live'        => $ver,
				'live_active' => ! empty( $p['active'] ),
				'active_here' => $mine ? $mine['active'] : false,
				'source'      => $source,
				'org_slug'    => $slug,
				'state'       => $mine ? 'differs' : 'missing',
				'newer_here'  => $mine && '' !== $mine['version'] && '' !== $ver && version_compare( $mine['version'], $ver, '>' ),
				'git'         => $mine ? $mine['git'] : false,
				'blocked'     => self::blocked( $file, $mine, $source ),
			);
		}
		return $rows;
	}

	/**
	 * Why this plugin can't be brought in line here, or ''.
	 *
	 * @param string     $file Plugin file.
	 * @param array|null $mine   This site's row for it, if installed.
	 * @param string     $source Where live's version would come from ('org' or 'live').
	 * @return string
	 */
	private static function blocked( $file, $mine, $source = 'org' ) {
		$folder = dirname( $file );
		if ( '.' !== $folder && dirname( plugin_basename( LIVEPULL_FILE ) ) === $folder ) {
			return __( 'This is LivePull\'s own folder here.', 'livepull' );
		}
		if ( $mine && ! empty( $mine['git'] ) ) {
			return __( 'Kept in Git on this site: update it with Git instead.', 'livepull' );
		}
		if ( 'live' === $source && ! self::files_from_live() ) {
			return __( 'Not from WordPress.org, so this copy of LivePull can\'t fetch it: update it by hand.', 'livepull' );
		}
		if ( ! $mine && '.' !== $folder && is_dir( WP_PLUGIN_DIR . '/' . $folder ) ) {
			return __( 'A different plugin already uses that folder here.', 'livepull' );
		}
		if ( ! $mine && '.' === $folder && file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
			return __( 'A different file with that name is already here.', 'livepull' );
		}
		return '';
	}

	/**
	 * A plugin file path as WordPress stores it: folder/file.php or file.php, nothing else.
	 *
	 * @param string $file Path from live.
	 * @return bool
	 */
	public static function valid_file( $file ) {
		return (bool) preg_match( '#^([A-Za-z0-9._-]+/)?[A-Za-z0-9._-]+\.php$#', $file ) && false === strpos( $file, '..' );
	}

	/** Whether this site lets WordPress install plugins at all (DISALLOW_FILE_MODS). */
	public static function can_install() {
		return function_exists( 'wp_is_file_mod_allowed' ) ? wp_is_file_mod_allowed( 'livepull_plugins' ) : ! ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS );
	}

	/**
	 * Bring one plugin in line with live: download live's version, check it, back up the current
	 * one, install. Switches it on afterwards if it's on at live (unless $activate is false, so a
	 * batch can be installed first and switched on in dependency order with activate()).
	 *
	 * @param string $file     Plugin file (from compare()).
	 * @param string $grant    Plugin-files grant from live (needed for plugins not from WordPress.org).
	 * @param bool   $activate Switch it on now if it's on at live.
	 * @return array|WP_Error Summary: file, name, from, to, backup, activate (switch on later).
	 */
	public static function update( $file, $grant = '', $activate = true ) {
		if ( ! self::can_install() ) {
			return new WP_Error( 'livepull_plugin_mods_off', __( 'This site blocks installing plugins, so LivePull can\'t update them here (DISALLOW_FILE_MODS in wp-config.php). Update them by hand, or ask your host.', 'livepull' ) );
		}
		$row = null;
		$cmp = self::compare();
		if ( is_wp_error( $cmp ) ) {
			return $cmp;
		}
		foreach ( $cmp as $c ) {
			if ( $c['file'] === $file ) {
				$row = $c;
			}
		}
		if ( ! $row ) {
			return new WP_Error( 'livepull_plugin_same', __( 'That plugin already matches live (or live doesn\'t have it).', 'livepull' ) );
		}
		if ( '' !== $row['blocked'] ) {
			return new WP_Error( 'livepull_plugin_blocked', $row['name'] . ': ' . $row['blocked'] );
		}
		$tmp = LivePull_Config::work_dir( 'plugin-in' ) . '/' . wp_generate_password( 20, false ) . '.zip';
		$got = 'org' === $row['source'] ? self::download_org( $row['org_slug'], $row['live'], $tmp ) : new WP_Error( 'livepull_plugin_from_live', '' );
		if ( ! is_wp_error( $got ) ) {
			$got = self::check_zip( $tmp, $file, $row['name'], $row['live'] );
			if ( is_wp_error( $got ) ) {
				wp_delete_file( $tmp ); // Not the plugin live has (e.g. a different plugin with that name): use live's own files.
			}
		}
		if ( is_wp_error( $got ) ) {
			// Not on WordPress.org at that version (or not from there at all): live's own files.
			if ( ! self::files_from_live() ) {
				wp_delete_file( $tmp );
				/* translators: 1: plugin name, 2: version */
				return new WP_Error( 'livepull_plugin_not_org', sprintf( __( 'WordPress.org doesn\'t have %1$s %2$s, so update it by hand.', 'livepull' ), $row['name'], $row['live'] ) );
			}
			$got = LivePull_Plugin_Files::fetch( $file, $row['name'], (string) $grant, $tmp );
			if ( ! is_wp_error( $got ) ) {
				$got = self::check_zip( $tmp, $file, $row['name'], $row['live'] );
			}
			if ( is_wp_error( $got ) ) {
				wp_delete_file( $tmp );
				return $got;
			}
		}
		$backup = '';
		if ( 'differs' === $row['state'] ) {
			$dir    = LivePull_Config::work_dir( 'plugin-backups' );
			$stem   = sanitize_file_name( str_replace( '/', '_', $file ) );
			$backup = $dir . '/' . $stem . '-' . sanitize_file_name( '' !== $row['here'] ? $row['here'] : 'unknown' ) . '-' . gmdate( 'Ymd-His' ) . '.zip';
			$made   = self::zip_plugin( $file, $backup );
			if ( is_wp_error( $made ) ) {
				wp_delete_file( $tmp );
				/* translators: %s: why the backup failed */
				return new WP_Error( 'livepull_plugin_backup', sprintf( __( 'Couldn\'t back up the current version first, so nothing was changed: %s', 'livepull' ), $made->get_error_message() ) );
			}
			self::prune_backups( $dir, $stem );
		}
		$done = '.' === dirname( $file ) ? self::install_single( $tmp, $file ) : self::install( $tmp );
		wp_delete_file( $tmp );
		if ( is_wp_error( $done ) ) {
			// WordPress's installer clears the old folder first: put this site's version back.
			$back = $backup ? self::restore( $backup, $file ) : false;
			$msg  = $done->get_error_message();
			if ( true === $back ) {
				/* translators: %s: why the install failed */
				$msg = sprintf( __( '%s The version that was here has been put back.', 'livepull' ), $msg );
			} elseif ( $backup ) {
				/* translators: 1: why the install failed, 2: backup file name */
				$msg = sprintf( __( '%1$s The version that was here couldn\'t be put back automatically: its backup is %2$s in LivePull\'s backups folder.', 'livepull' ), $msg, basename( $backup ) );
			}
			return new WP_Error( $done->get_error_code(), $msg );
		}
		wp_clean_plugins_cache( true );
		$later = $row['live_active'] && ! is_plugin_active( $file );
		$note  = '';
		if ( $later && $activate ) {
			$on = activate_plugin( $file );
			if ( is_wp_error( $on ) ) {
				/* translators: %s: why it couldn't be switched on */
				$note = sprintf( __( 'installed, but couldn\'t be switched on: %s', 'livepull' ), $on->get_error_message() );
			}
			$later = false;
		}
		LivePull_History::add(
			'plugins',
			array(),
			array(
				'note'   => sprintf( '%s: %s → %s', $row['name'], '' !== $row['here'] ? $row['here'] : ( 'differs' === $row['state'] ? 'no version' : 'not installed' ), $row['live'] ) . ( $note ? ' (' . $note . ')' : '' ),
				'backup' => $backup,
			)
		);
		return array(
			'file'     => $file,
			'name'     => $row['name'],
			'from'     => $row['here'],
			'to'       => $row['live'],
			'backup'   => $backup ? basename( $backup ) : '',
			'activate' => $later,
			'note'     => $note,
		);
	}

	/**
	 * Switch on plugins that are on at live, in an order that works: plugins that need others
	 * ("Requires Plugins") go after them, so this simply retries until nothing more can be done.
	 *
	 * @param string[] $files Plugin files.
	 * @return array file => true or an error message.
	 */
	public static function activate( array $files ) {
		wp_clean_plugins_cache( true );
		$left = array_values( array_filter( $files, array( __CLASS__, 'valid_file' ) ) );
		$out  = array();
		for ( $pass = 0; $pass < 5 && $left; $pass++ ) {
			$next = array();
			foreach ( $left as $f ) {
				if ( is_plugin_active( $f ) ) {
					$out[ $f ] = true;
					continue;
				}
				$r = activate_plugin( $f );
				if ( is_wp_error( $r ) ) {
					$out[ $f ] = $r->get_error_message();
					$next[]    = $f;
				} else {
					$out[ $f ] = true;
				}
			}
			if ( count( $next ) === count( $left ) ) {
				break; // No progress.
			}
			$left = $next;
		}
		return $out;
	}

	/**
	 * Put a plugin back from its backup zip (after a failed install).
	 *
	 * @param string $backup Backup zip.
	 * @param string $file   Plugin file.
	 * @return true|WP_Error
	 */
	private static function restore( $backup, $file ) {
		global $wp_filesystem;
		$fs = self::filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		if ( ! self::valid_file( $file ) ) {
			return new WP_Error( 'livepull_plugin_restore', 'Not a plugin file.' );
		}
		// Unpack next to LivePull's backups, then move it into place.
		$tmp = LivePull_Config::work_dir( 'plugin-in' ) . '/' . wp_generate_password( 12, false );
		$ok  = unzip_file( $backup, $tmp );
		if ( is_wp_error( $ok ) ) {
			$wp_filesystem->delete( $tmp, true );
			return $ok;
		}
		$name = '.' === dirname( $file ) ? $file : dirname( $file );
		$dest = trailingslashit( $wp_filesystem->wp_plugins_dir() ) . $name;
		$wp_filesystem->delete( $dest, true ); // No half-installed files left mixed in.
		$moved = $wp_filesystem->move( $tmp . '/' . $name, $dest, true );
		$wp_filesystem->delete( $tmp, true );
		return $moved ? true : new WP_Error( 'livepull_plugin_restore', 'Couldn\'t move the backup into place.' );
	}

	/** Keep the newest few backups of one plugin. */
	private static function prune_backups( $dir, $stem ) {
		$files = (array) glob( $dir . '/' . $stem . '-*.zip' );
		usort(
			$files,
			function ( $a, $b ) {
				return filemtime( $b ) - filemtime( $a );
			}
		);
		foreach ( array_slice( $files, self::KEEP_BACKUPS ) as $old ) {
			wp_delete_file( $old );
		}
	}

	/**
	 * WordPress.org's download address for one version of a plugin.
	 *
	 * @param string $slug    Plugin slug.
	 * @param string $version Version.
	 * @return string
	 */
	public static function org_url( $slug, $version ) {
		return 'https://downloads.wordpress.org/plugin/' . rawurlencode( $slug ) . '.' . rawurlencode( $version ) . '.zip';
	}

	/**
	 * Download a plugin version from WordPress.org.
	 *
	 * @return true|WP_Error
	 */
	private static function download_org( $slug, $version, $dest ) {
		if ( '' === $slug || '' === $version || ! preg_match( '/^[A-Za-z0-9._-]+$/', $version ) ) {
			return new WP_Error( 'livepull_plugin_org', __( 'WordPress.org has no download for that version.', 'livepull' ) );
		}
		$res = wp_safe_remote_get( self::org_url( $slug, $version ), array( 'timeout' => 120, 'stream' => true, 'filename' => $dest ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			wp_delete_file( $dest );
			return new WP_Error( 'livepull_plugin_org', __( 'WordPress.org doesn\'t have that version.', 'livepull' ) );
		}
		return true;
	}

	/**
	 * The zip must unpack to exactly this plugin's folder (or single file), so installing it
	 * replaces the right plugin rather than adding another, and must be the plugin live has:
	 * its main file says the same name and version.
	 *
	 * @param string $zip_path Downloaded zip.
	 * @param string $file     Plugin file it should contain.
	 * @param string $name     Live's plugin name.
	 * @param string $version  Live's version.
	 * @return true|WP_Error
	 */
	private static function check_zip( $zip_path, $file, $name = '', $version = '' ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'livepull_plugin_zip', __( 'This server can\'t open zip files (its PHP has no zip extension). Ask your host to add it.', 'livepull' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'livepull_plugin_zip', __( 'The downloaded plugin isn\'t a valid zip file, so it wasn\'t installed.', 'livepull' ) );
		}
		$label = '' !== $name ? $name : $file;
		$want  = '.' === dirname( $file ) ? '' : dirname( $file ) . '/';
		$main  = $want . basename( $file );
		$count = $zip->numFiles; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property.
		for ( $i = 0; $i < $count; $i++ ) {
			$entry = (string) $zip->getNameIndex( $i );
			$bad   = false !== strpos( $entry, '..' ) || false !== strpos( $entry, '\\' ) || 0 === strpos( $entry, '/' ) || preg_match( '/^[A-Za-z]:/', $entry )
				|| ( '' !== $want && 0 !== strpos( $entry, $want ) && rtrim( $want, '/' ) !== rtrim( $entry, '/' ) )
				|| ( '' === $want && basename( $file ) !== $entry );
			if ( $bad ) {
				$zip->close();
				/* translators: %s: plugin name */
				return new WP_Error( 'livepull_plugin_zip', sprintf( __( 'The download for %s unpacks to a different place than the plugin here, so it wasn\'t installed.', 'livepull' ), $label ) );
			}
		}
		$head = $zip->getFromName( $main, 8192 );
		$zip->close();
		if ( false === $head ) {
			/* translators: %s: plugin name */
			return new WP_Error( 'livepull_plugin_zip', sprintf( __( 'The download for %s is missing the plugin\'s main file, so it wasn\'t installed.', 'livepull' ), $label ) );
		}
		$got = function ( $field ) use ( $head ) {
			return preg_match( '/^[ \t\/*#@]*' . preg_quote( $field, '/' ) . ':(.*)$/mi', $head, $m ) ? trim( wp_strip_all_tags( preg_replace( '/\s*(?:\*\/|\?>).*/', '', $m[1] ) ) ) : '';
		};
		if ( '' !== $version && $got( 'Version' ) !== $version ) {
			/* translators: 1: plugin name, 2: version downloaded, 3: live's version */
			return new WP_Error( 'livepull_plugin_zip', sprintf( __( 'The download for %1$s is version %2$s, not live\'s %3$s, so it wasn\'t installed.', 'livepull' ), $label, $got( 'Version' ), $version ) );
		}
		if ( '' !== $name && 0 !== strcasecmp( $got( 'Plugin Name' ), trim( $name ) ) ) {
			/* translators: 1: plugin name, 2: name of the plugin that was downloaded */
			return new WP_Error( 'livepull_plugin_zip', sprintf( __( 'The download for %1$s is a different plugin (%2$s), so it wasn\'t installed.', 'livepull' ), $label, $got( 'Plugin Name' ) ) );
		}
		return true;
	}

	/**
	 * Install a plugin folder zip over the current version with WordPress's own installer.
	 *
	 * @return true|WP_Error
	 */
	private static function install( $zip_path ) {
		$fs = self::filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $zip_path, array( 'overwrite_package' => true ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( is_wp_error( $skin->result ) ) {
			return $skin->result;
		}
		if ( $skin->get_errors()->has_errors() ) {
			return $skin->get_errors();
		}
		if ( ! $result ) {
			return new WP_Error( 'livepull_plugin_install', __( 'WordPress couldn\'t install the plugin.', 'livepull' ) );
		}
		return true;
	}

	/**
	 * Install a single-file plugin (one .php file in the plugins folder): WordPress's installer
	 * would put it in a new folder, so unzip it and put the file in place.
	 *
	 * @return true|WP_Error
	 */
	private static function install_single( $zip_path, $file ) {
		global $wp_filesystem;
		$fs = self::filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		$tmp = LivePull_Config::work_dir( 'plugin-in' ) . '/' . wp_generate_password( 12, false );
		$ok  = unzip_file( $zip_path, $tmp );
		if ( is_wp_error( $ok ) ) {
			$wp_filesystem->delete( $tmp, true );
			return $ok;
		}
		$moved = $wp_filesystem->move( $tmp . '/' . basename( $file ), WP_PLUGIN_DIR . '/' . $file, true );
		$wp_filesystem->delete( $tmp, true );
		return $moved ? true : new WP_Error( 'livepull_plugin_install', __( 'Couldn\'t put the plugin file in place.', 'livepull' ) );
	}

	/** WordPress's file access, loaded for installing. */
	private static function filesystem() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		if ( ! WP_Filesystem() ) {
			return new WP_Error( 'livepull_plugin_fs', __( 'WordPress can\'t write to the plugins folder on this site without FTP details. Ask your host to make wp-content/plugins writable, or update these plugins by hand.', 'livepull' ) );
		}
		return true;
	}
}
