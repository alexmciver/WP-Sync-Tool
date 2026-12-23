<?php
defined( 'ABSPATH' ) || exit;

// LivePull's job is moving content between databases, so it reads and writes tables directly
// (always through $wpdb with prepared values). Results are never cached on purpose: each read
// must see the database as it is right now.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * LivePull screen.
 *
 * Live site:  shows the URL + key to paste into the local site.
 * Local site: connect to live, preview, pull, resolve conflicts, see local changes.
 */
final class LivePull_Admin {

	const SLUG = 'livepull';
	const CAP  = 'manage_options';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		// Finish a "Copy everything" whose last request ended while moving files into place.
		add_action( 'admin_init', array( __CLASS__, 'resume_copy' ) );
		add_action( 'admin_post_livepull_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_livepull_schedule', array( __CLASS__, 'save_schedule' ) );
		foreach ( array( 'status', 'pull', 'resolve', 'local_changes', 'cancel', 'restore', 'full', 'forget_held', 'compare', 'health', 'diagnostics', 'push_plan', 'push', 'full_request', 'full_request_status', 'plugins_compare', 'plugins_update', 'plugins_activate' ) as $a ) {
			add_action( 'wp_ajax_livepull_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
	}

	/** Echo translated text that contains simple formatting (bold, italics, code, links). */
	private static function kses_e( $html ) {
		echo wp_kses( $html, array( 'strong' => array(), 'em' => array(), 'code' => array(), 'br' => array(), 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) );
	}

	public static function resume_copy() {
		if ( current_user_can( self::CAP ) && LivePull_Full::placing() ) {
			LivePull_Full::resume_placing();
		}
	}

	public static function menu() {
		// Its own item in the admin sidebar (just below Tools), not tucked under Tools.
		self::$hook = add_menu_page( 'LivePull', 'LivePull', self::CAP, self::SLUG, array( __CLASS__, 'render' ), 'dashicons-update', 76 );
		if ( self::$hook ) {
			add_action( 'load-' . self::$hook, array( __CLASS__, 'old_link' ) );
		}
	}

	/**
	 * Old links to Tools → LivePull (bookmarks, emails, other sites' links): WordPress would still
	 * draw the screen at tools.php, under the Tools menu. Send them to the same screen in its new
	 * place instead (runs before any output).
	 */
	public static function old_link() {
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads which screen was asked for.
		if ( 'tools.php' === $pagenow && isset( $_GET['page'] ) && self::SLUG === $_GET['page'] ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the same query, passed on unchanged.
			wp_safe_redirect( add_query_arg( urlencode_deep( map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ) ), admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	/** Screen hook of the LivePull page, set when the menu is added. */
	private static $hook = '';

	/** admin_enqueue_scripts: load the page's files on the LivePull screen only. */
	public static function enqueue( $hook_suffix ) {
		if ( self::$hook && $hook_suffix === self::$hook ) {
			self::assets();
		}
	}

	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	public static function assets() {
		// Works whether installed as a normal plugin or a must-use plugin.
		$base = plugins_url( 'assets/', LIVEPULL_FILE );
		wp_enqueue_style( 'livepull-admin', $base . 'admin.css', array(), LivePull_Config::VERSION );
		wp_enqueue_script( 'livepull-admin', $base . 'admin.js', array( 'wp-i18n' ), LivePull_Config::VERSION, true );
		wp_set_script_translations( 'livepull-admin', 'livepull' );
		wp_add_inline_script( 'livepull-admin', self::noscript_note(), 'before' );
		wp_localize_script( 'livepull-admin', 'LIVEPULL', array(
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( 'livepull' ),
			'configured' => (bool) LivePull_Config::remote(),
		) );
	}

	/** If the script fails to load, say so instead of spinning forever (printed before it, so it runs either way). */
	private static function noscript_note() {
		return 'window.addEventListener("load",function(){if(!window.LIVEPULL_LOADED){var s=document.getElementById("livepull-status");if(s&&s.classList.contains("is-loading")){s.className="livepull-statusline is-error";var t=s.querySelector(".livepull-status-text")||s;t.textContent=' . wp_json_encode( __( 'The LivePull script did not load (check the plugin files are complete, and that no optimisation plugin is blocking assets/admin.js).', 'livepull' ) ) . ';}}});';
	}

	/* ================================================================ Save */

	public static function save() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'livepull' ) );
		}
		check_admin_referer( 'livepull_save' );
		$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$msg = 'saved';

		if ( 'connect' === $do && ! defined( 'LIVEPULL_REMOTE' ) ) {
			$url  = isset( $_POST['remote'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['remote'] ) ) ) ) : '';
			$key  = isset( $_POST['remote_key'] ) ? preg_replace( '/\s+/', '', sanitize_text_field( wp_unslash( $_POST['remote_key'] ) ) ) : '';
			$code = isset( $_POST['code'] ) ? self::parse_code( sanitize_text_field( wp_unslash( $_POST['code'] ) ) ) : null;
			if ( $code ) {
				list( $url, $key ) = $code;
			} elseif ( ! empty( $_POST['code'] ) ) {
				wp_safe_redirect( self::url( array( 'msg' => 'badcode' ) ) );
				exit;
			}
			if ( '' === $url ) {
				wp_safe_redirect( self::url( array( 'msg' => 'nourl' ) ) );
				exit;
			}
			update_option( 'livepull_remote', untrailingslashit( $url ), false );
			LivePull_Quiet::remember_home();
			update_option( 'livepull_role', 'local', false );
			if ( '' !== $key && ! defined( 'LIVEPULL_REMOTE_SECRET' ) ) {
				update_option( 'livepull_remote_secret', $key, false );
			}
			$msg = 'connected';
		} elseif ( 'disconnect' === $do && ! defined( 'LIVEPULL_REMOTE' ) ) {
			delete_option( 'livepull_remote' );
			delete_option( 'livepull_remote_secret' );
			$msg = 'disconnected';
		} elseif ( 'quiet_clear' === $do ) {
			LivePull_Quiet::clear();
			wp_safe_redirect( self::url( array( 'tab' => 'settings', 'msg' => 'saved' ) ) . '#livepull-quiet' );
			exit;
		} elseif ( 'quiet' === $do ) {
			update_option( 'livepull_block_tracking', empty( $_POST['tracking'] ) ? 'off' : 'on', false );
			update_option( 'livepull_hold_email', empty( $_POST['email'] ) ? 'off' : 'on', false );
			wp_safe_redirect( self::url( array( 'tab' => 'settings', 'msg' => 'saved' ) ) . '#livepull-quiet' );
			exit;
		} elseif ( 'undo' === $do ) {
			// Put back what a change log row removed (a deleted item, or a menu's place).
			$row  = isset( $_POST['row'] ) ? absint( wp_unslash( $_POST['row'] ) ) : 0;
			$tab  = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
			$done = LivePull_Undo::put_back( $row );
			if ( is_wp_error( $done ) ) {
				set_transient( 'livepull_undo_error_' . get_current_user_id(), $done->get_error_message(), 5 * MINUTE_IN_SECONDS );
			}
			wp_safe_redirect( self::url( array_filter( array( 'tab' => $tab, 'msg' => is_wp_error( $done ) ? 'undo_failed' : 'undone', 'lp_log' => '1' ) ) ) . '#livepull-log' );
			exit;
		} elseif ( 'fullcopy' === $do && ! defined( 'LIVEPULL_ALLOW_FULL_COPY' ) ) {
			$allow = isset( $_POST['allow'] ) ? sanitize_key( wp_unslash( $_POST['allow'] ) ) : 'off';
			if ( 'hour' === $allow ) {
				$code = LivePull_Full::grant();
				set_transient( 'livepull_full_grant_' . get_current_user_id(), $code, 10 * MINUTE_IN_SECONDS );
			} else {
				LivePull_Full::revoke();
			}
			wp_safe_redirect( self::url( array( 'msg' => 'saved' ) ) . '#livepull-copy-code' ); // Straight to the code.
			exit;
		} elseif ( 'role' === $do ) {
			$role = isset( $_POST['role'] ) && 'live' === $_POST['role'] ? 'live' : 'local';
			update_option( 'livepull_role', $role, false );
			if ( 'live' === $role && strlen( LivePull_Config::secret() ) < 32 && ! defined( 'LIVEPULL_SECRET' ) ) {
				update_option( 'livepull_secret', bin2hex( random_bytes( 32 ) ), false );
			}
			$msg = '';
		} elseif ( 'stats' === $do ) {
			$on = isset( $_POST['stats'] ) && 'on' === sanitize_key( wp_unslash( $_POST['stats'] ) ) && ! LivePull_Stats::forced_off();
			if ( ! LivePull_Stats::forced_off() ) { // LIVEPULL_DISABLE_STATS leaves the saved choice alone.
				LivePull_Stats::set( $on );
			}
			$back = isset( $_POST['from'] ) && 'settings' === sanitize_key( wp_unslash( $_POST['from'] ) ) ? array( 'tab' => 'settings' ) : array();
			wp_safe_redirect( self::url( array_merge( $back, array( 'msg' => $on ? 'stats_on' : 'stats_off' ) ) ) );
			exit;
		} elseif ( 'groups' === $do ) {
			$on = isset( $_POST['groups'] ) && is_array( $_POST['groups'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['groups'] ) ) : array();
			LivePull_Config::save_groups( $on );
			wp_safe_redirect( self::url( array( 'tab' => 'settings', 'msg' => 'groups' ) ) );
			exit;
		} elseif ( 'push_allow' === $do ) {
			$ttls = array(
				'1h' => HOUR_IN_SECONDS,
				'1d' => DAY_IN_SECONDS,
				'7d' => 7 * DAY_IN_SECONDS,
			);
			$when = isset( $_POST['expires'] ) ? sanitize_key( wp_unslash( $_POST['expires'] ) ) : '1h';
			$code = LivePull_Push::enable( isset( $ttls[ $when ] ) ? $ttls[ $when ] : HOUR_IN_SECONDS, ! empty( $_POST['allow_scripts'] ) );
			if ( ! is_wp_error( $code ) ) {
				// Shown once, on the next screen, to this administrator only.
				set_transient( 'livepull_push_code_' . get_current_user_id(), $code, 10 * MINUTE_IN_SECONDS );
			}
			$msg = 'pushon';
		} elseif ( 'copy_decide' === $do ) {
			$id  = isset( $_POST['request'] ) ? sanitize_text_field( wp_unslash( $_POST['request'] ) ) : '';
			$yes = isset( $_POST['decision'] ) && 'approve' === sanitize_key( wp_unslash( $_POST['decision'] ) );
			$ok  = LivePull_Full::decide_request( $id, $yes );
			wp_safe_redirect( self::url( array( 'msg' => $ok ? ( $yes ? 'copy_approved' : 'copy_declined' ) : 'copy_gone' ) ) );
			exit;
		} elseif ( 'push_scripts' === $do ) {
			LivePull_Push::set_scripts_allowed( ! empty( $_POST['allow_scripts'] ) );
			$msg = 'saved';
		} elseif ( 'push_off' === $do ) {
			LivePull_Push::disable();
			$msg = 'pushoff';
		} elseif ( 'push_undo' === $do ) {
			$id = isset( $_POST['push'] ) ? sanitize_text_field( wp_unslash( $_POST['push'] ) ) : '';
			$r  = LivePull_Push::undo( $id, ! empty( $_POST['force'] ) );
			if ( is_wp_error( $r ) ) {
				set_transient( 'livepull_push_msg_' . get_current_user_id(), array( 'push' => $id, 'error' => $r->get_error_message(), 'changed' => 'livepull_push_undo_changed' === $r->get_error_code() ), 10 * MINUTE_IN_SECONDS );
				$msg = '';
			} else {
				$msg = 'pushundone';
			}
		} elseif ( 'push_code' === $do ) {
			$r = LivePull_Pusher::connect( isset( $_POST['push_code'] ) ? sanitize_text_field( wp_unslash( $_POST['push_code'] ) ) : '' );
			if ( is_wp_error( $r ) ) {
				set_transient( 'livepull_push_msg_' . get_current_user_id(), array( 'error' => $r->get_error_message() ), 10 * MINUTE_IN_SECONDS );
				$msg = '';
			} else {
				$msg = 'pushcode';
			}
			wp_safe_redirect( self::url( array_filter( array( 'tab' => 'push', 'msg' => $msg ) ) ) );
			exit;
		} elseif ( 'push_stop' === $do ) {
			$state = LivePull_Pusher::current();
			if ( $state ) {
				$outcome = LivePull_Pusher::abort( $state, __( 'Stopped on this site after the push was left unfinished.', 'livepull' ) );
				set_transient( 'livepull_push_msg_' . get_current_user_id(), array( 'error' => $outcome ), 300 );
			}
			wp_safe_redirect( self::url( array( 'tab' => 'push' ) ) );
			exit;
		} elseif ( 'push_forget' === $do ) {
			LivePull_Pusher::disconnect();
			wp_safe_redirect( self::url( array( 'tab' => 'push' ) ) );
			exit;
		} elseif ( 'generate' === $do && ! defined( 'LIVEPULL_SECRET' ) ) {
			update_option( 'livepull_secret', bin2hex( random_bytes( 32 ) ), false );
			$msg = 'key';
		}
		wp_safe_redirect( self::url( $msg ? array( 'msg' => $msg ) : array() ) );
		exit;
	}

	/** A connection code carries the live URL and key in one paste: "livepull1:" + base64(JSON). */
	public static function make_code() {
		return 'livepull1:' . base64_encode( wp_json_encode( array( 'u' => home_url(), 'k' => LivePull_Config::secret() ) ) ); // phpcs:ignore
	}

	/** @return array{0:string,1:string}|null [ url, key ] */
	public static function parse_code( $code ) {
		$code = trim( (string) $code );
		// "wpsync1:" codes come from the plugin's earlier name (WP Sync).
		if ( ! preg_match( '/^(?:livepull1|wpsync1):(.+)$/s', $code, $m ) ) {
			return null;
		}
		$data = json_decode( (string) base64_decode( $m[1], true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding the connection code the user pasted.
		if ( ! is_array( $data ) || empty( $data['u'] ) || empty( $data['k'] ) || ! is_string( $data['u'] ) || ! is_string( $data['k'] ) || strlen( $data['k'] ) < 32 ) {
			return null;
		}
		$url = esc_url_raw( $data['u'] );
		return $url ? array( untrailingslashit( $url ), preg_replace( '/\s+/', '', $data['k'] ) ) : null;
	}

	/* ============================================================== Render */

	/** Which tab to open first (from the address, e.g. after saving settings). */
	private static function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which tab is open.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'pull';
		return in_array( $tab, array( 'pull', 'push', 'conflicts', 'history', 'plugins', 'copy', 'backups', 'settings' ), true ) ? $tab : 'pull';
	}

	/** "live", "local" or "" (not chosen yet). A site connected to live is always local. */
	public static function role() {
		return LivePull_Config::role();
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which screen to show.
		if ( isset( $_GET['view'] ) && 'changes' === $_GET['view'] ) {
			LivePull_Changelog::render();
			return;
		}
		$role = self::role();
		$msgs = array(
			'connected'    => __( 'Connected. Checking live…', 'livepull' ),
			'disconnected' => __( 'Disconnected from live.', 'livepull' ),
			'key'          => __( 'New key made. Copy the new connection code into your local site.', 'livepull' ),
			'restored'     => __( 'Backup restored. You may need to log in again if you were logged out.', 'livepull' ),
			'saved'        => __( 'Saved.', 'livepull' ),
			'schedule'     => __( 'Schedule saved.', 'livepull' ),
			'groups'       => __( 'Saved. From now on, pulls follow these choices. Anything you just switched on that already exists on live comes across with More options → "Compare all content with live" on your next pull.', 'livepull' ),
			'badcode'      => __( 'That connection code isn\'t valid. Copy it again from LivePull on the live site (use the Copy button).', 'livepull' ),
			'nourl'        => __( 'Paste the connection code from the live site, or fill in its URL and key.', 'livepull' ),
			'pushon'       => __( 'Pushes allowed. Copy the push code below into your staging site.', 'livepull' ),
			'pushoff'      => __( 'Pushes switched off. The push key no longer works.', 'livepull' ),
			'pushundone'   => __( 'Push undone: everything it changed is back as it was, and what it added is gone.', 'livepull' ),
			'pushcode'     => __( 'Push code saved.', 'livepull' ),
			'stats_on'     => __( 'Thank you. Anonymous usage stats are on. You can switch them off any time under Settings.', 'livepull' ),
			'stats_off'    => __( 'Anonymous usage stats are off. Nothing is sent.', 'livepull' ),
			'copy_approved' => __( 'Approved. The other site carries on in a few seconds; you can close this tab.', 'livepull' ),
			'copy_declined' => __( 'Declined. Nothing was copied or sent.', 'livepull' ),
			'copy_gone'     => __( 'That request has expired or was already answered. Start again on the other site if you still want it.', 'livepull' ),
			'undone'        => __( 'Put back. It\'s listed at the top of the change log as "put back", with your name.', 'livepull' ),
			'undo_failed'   => (string) get_transient( 'livepull_undo_error_' . get_current_user_id() ),
		);
		if ( '' === $msgs['undo_failed'] ) {
			$msgs['undo_failed'] = __( 'That couldn\'t be put back.', 'livepull' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which fixed message to show after a redirect.
		$msg = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : ( isset( $_GET['restored'] ) ? 'restored' : '' );
		?>
		<div class="wrap livepull">
			<h1><?php esc_html_e( 'LivePull', 'livepull' ); ?> <span class="livepull-version">v<?php echo esc_html( LivePull_Config::VERSION ); ?> &middot; <a href="<?php echo esc_url( LivePull_Changelog::url() ); ?>"><?php esc_html_e( 'What\'s new', 'livepull' ); ?></a></span>
				<?php do_action( 'livepull_admin_title_actions' ); ?>
			</h1>
			<?php LivePull_Changelog::notice(); ?>
			<?php LivePull_Stats::maybe_ask(); ?>
			<?php if ( LivePull_Quiet::is_copy() && ( LivePull_Quiet::blocking_tracking() || LivePull_Quiet::holding_email() ) ) : ?>
				<p class="livepull-quiet-note description"><?php self::kses_e( sprintf( /* translators: 1: what's switched on, 2: Settings link */ __( 'Quiet copy: %1$s. <a href="%2$s">Change</a>', 'livepull' ), esc_html( implode( ', ', array_filter( array( LivePull_Quiet::blocking_tracking() ? __( 'tracking taken out of pages', 'livepull' ) : '', LivePull_Quiet::holding_email() ? sprintf( /* translators: %d: emails held */ _n( 'email held (%d so far)', 'email held (%d so far)', count( LivePull_Quiet::held() ), 'livepull' ), count( LivePull_Quiet::held() ) ) : '' ) ) ) ), esc_url( self::url( array( 'tab' => 'settings' ) ) . '#livepull-quiet' ) ) ); ?></p>
			<?php endif; ?>
			<?php do_action( 'livepull_admin_notices' ); ?>
			<?php
			$push_msg = get_transient( 'livepull_push_msg_' . get_current_user_id() );
			if ( $push_msg ) :
				delete_transient( 'livepull_push_msg_' . get_current_user_id() );
				?>
				<div class="notice notice-error"><p><?php echo esc_html( $push_msg['error'] ); ?></p>
				<?php if ( ! empty( $push_msg['changed'] ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Undo anyway? The client\'s changes to those items since the push will be lost too.', 'livepull' ) ) ); ?>);">
						<?php wp_nonce_field( 'livepull_save' ); ?>
						<input type="hidden" name="action" value="livepull_save"><input type="hidden" name="do" value="push_undo"><input type="hidden" name="force" value="1">
						<input type="hidden" name="push" value="<?php echo esc_attr( $push_msg['push'] ); ?>">
						<p><button class="button"><?php esc_html_e( 'Undo anyway', 'livepull' ); ?></button></p>
					</form>
				<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ( isset( $msgs[ $msg ] ) ) : ?>
				<div class="notice notice-<?php echo in_array( $msg, array( 'badcode', 'nourl', 'copy_gone', 'undo_failed' ), true ) ? 'error' : 'success'; ?> is-dismissible"><p><?php echo esc_html( $msgs[ $msg ] ); ?></p></div>
			<?php endif; ?>
			<?php self::approval_box(); ?>
			<?php
			$missing_plugins = get_option( 'livepull_copy_missing_plugins' );
			if ( is_array( $missing_plugins ) && $missing_plugins ) :
				delete_option( 'livepull_copy_missing_plugins' );
				?>
				<div class="notice notice-info is-dismissible"><p><?php echo esc_html( sprintf( /* translators: %s: plugin folder names */ __( 'Copy everything: live also runs plugins that aren\'t installed here, so they were left off: %s. Install them here if you need them.', 'livepull' ), implode( ', ', array_map( 'sanitize_text_field', $missing_plugins ) ) ) ); ?></p></div>
			<?php endif; ?>
			<?php
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$copies = array();
			foreach ( get_plugins() as $file => $data ) {
				// LivePull itself, under any folder name: not other plugins whose names start with
				// "LivePull" (such as LivePull Stats Receiver).
				if ( isset( $data['TextDomain'] ) && 'livepull' === $data['TextDomain'] ) {
					$copies[ $file ] = $data['Version'];
				}
			}
			if ( count( $copies ) > 1 ) :
				?>
				<div class="notice notice-warning"><p><?php self::kses_e( sprintf( /* translators: 1: list of copies, 2: folder name, 3: Plugins screen URL */ __( '<strong>LivePull is installed more than once</strong> (%1$s). Only the copy in <code>%2$s</code> is running. Delete the others on the <a href="%3$s">Plugins</a> screen (deactivate first) so updates go to the right one.', 'livepull' ), esc_html( implode( ', ', array_map( function ( $f, $v ) { return dirname( $f ) . ' v' . $v; }, array_keys( $copies ), $copies ) ) ), esc_html( dirname( plugin_basename( LIVEPULL_FILE ) ) ), esc_url( admin_url( 'plugins.php' ) ) ) ); ?></p></div>
			<?php endif; ?>
			<?php
			$place_errors = get_option( 'livepull_full_place_errors' );
			if ( $place_errors ) :
				delete_option( 'livepull_full_place_errors' );
				?>
				<div class="notice notice-warning"><p><strong><?php esc_html_e( 'Copy everything finished, with problems moving some files:', 'livepull' ); ?></strong> <?php echo esc_html( implode( ' ', array_slice( (array) $place_errors, -3 ) ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( is_multisite() ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'This site is part of a multisite network. Other sites can pull from it, push to it and copy it. Pulling into a site on a network isn\'t supported yet.', 'livepull' ); ?></p></div>
			<?php endif; ?>

			<?php
			if ( 'local' === $role && LivePull_Config::remote() ) {
				self::render_local();
			} elseif ( 'local' === $role ) {
				self::render_connect();
			} elseif ( 'live' === $role ) {
				self::render_live();
			} else {
				self::render_choose();
			}
			?>
		</div>
		<?php
	}

	/** A small form that switches which kind of site this is. */
	private static function role_button( $role, $label, $class = 'button-link' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="livepull-inline">
			<?php wp_nonce_field( 'livepull_save' ); ?>
			<input type="hidden" name="action" value="livepull_save">
			<input type="hidden" name="do" value="role">
			<input type="hidden" name="role" value="<?php echo esc_attr( $role ); ?>">
			<button class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/** First visit: one question. */
	private static function render_choose() {
		?>
		<p class="livepull-lead"><?php esc_html_e( 'LivePull brings the changes your client makes on their live site into your local or staging copy, without overwriting your own work.', 'livepull' ); ?></p>
		<h2 class="livepull-question"><?php esc_html_e( 'Which site is this?', 'livepull' ); ?></h2>
		<div class="livepull-grid livepull-choices">
			<div class="livepull-card livepull-choice">
				<h3><?php esc_html_e( 'The live site', 'livepull' ); ?></h3>
				<p><?php esc_html_e( 'The real website your client edits. LivePull quietly notes what changes here so your copy can fetch it. Your content and settings here are never changed.', 'livepull' ); ?></p>
				<?php self::role_button( 'live', __( 'This is the live site', 'livepull' ), 'button button-primary button-hero' ); ?>
			</div>
			<div class="livepull-card livepull-choice">
				<h3><?php esc_html_e( 'My local or staging copy', 'livepull' ); ?></h3>
				<p><?php esc_html_e( 'Where you develop. You\'ll connect it to the live site once, then pull changes whenever you like.', 'livepull' ); ?></p>
				<?php self::role_button( 'local', __( 'This is my copy', 'livepull' ), 'button button-primary button-hero' ); ?>
			</div>
		</div>
		<?php
	}

	/** Local copy, not connected yet: three steps. */
	private static function render_connect() {
		?>
		<div class="livepull-card livepull-setup">
			<h2><?php esc_html_e( 'Connect this copy to the live site', 'livepull' ); ?></h2>
			<ol class="livepull-steps">
				<li><?php self::kses_e( __( 'Install and activate LivePull on the <strong>live</strong> site.', 'livepull' ) ); ?></li>
				<li><?php self::kses_e( __( 'There, open <strong>LivePull</strong>, choose <em>This is the live site</em> and press <strong>Copy</strong> next to the connection code.', 'livepull' ) ); ?></li>
				<li><?php esc_html_e( 'Paste it here:', 'livepull' ); ?></li>
			</ol>
			<?php self::connect_form(); ?>
			<p class="livepull-switch"><?php self::role_button( 'live', __( 'Wrong one? This is actually the live site', 'livepull' ) ); ?></p>
		</div>
		<?php
	}

	/** Live site: only what's needed here. */
	private static function render_live() {
		global $wpdb;
		$secret = LivePull_Config::secret();
		$count  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE source = 'local'", LivePull_Config::table() ) );
		?>
		<div class="livepull-card livepull-setup">
			<h2><?php esc_html_e( 'This is the live site', 'livepull' ); ?></h2>
			<p class="livepull-statusline is-ok"><span class="livepull-dot"></span> <?php echo esc_html( sprintf( /* translators: %d: number of changes */ _n( 'Noting changes as they happen: %d recorded so far.', 'Noting changes as they happen: %d recorded so far.', $count, 'livepull' ), $count ) ); ?></p>
			<?php if ( strlen( $secret ) >= 32 ) : ?>
				<p><?php self::kses_e( __( 'Copy this code into <strong>LivePull</strong> on your local or staging copy. That\'s all.', 'livepull' ) ); ?></p>
				<p class="livepull-copy livepull-copy-big"><input type="password" readonly class="large-text code" value="<?php echo esc_attr( self::make_code() ); ?>" aria-label="<?php esc_attr_e( 'Connection code', 'livepull' ); ?>"><button type="button" class="button livepull-reveal"><?php esc_html_e( 'Show', 'livepull' ); ?></button><button type="button" class="button button-primary livepull-copy-btn"><?php esc_html_e( 'Copy', 'livepull' ); ?></button></p>
				<p class="description"><?php esc_html_e( 'It contains this site\'s address and a key that only lets a site read content. Treat it like a password.', 'livepull' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'First, make a key for this site.', 'livepull' ); ?></p>
			<?php endif; ?>
			<p class="livepull-switch"><?php self::role_button( 'local', __( 'Wrong one? This is my local copy', 'livepull' ) ); ?></p>
		</div>
		<?php
		self::render_push_live();
		echo '<div class="livepull-card livepull-changelog">';
		self::recent_changes( true );
		echo '</div>';
		self::render_stats_card();
		self::render_source( true, __( 'Key and full copies', 'livepull' ) );
	}

	/** Live: allow pushes from staging, and the pushes received (with undo). */
	private static function render_push_live() {
		LivePull_Push::cleanup_stale();
		$s       = LivePull_Push::settings();
		$on      = LivePull_Push::enabled();
		$code    = get_transient( 'livepull_push_code_' . get_current_user_id() );
		$records = LivePull_Push::records();
		if ( $code ) {
			delete_transient( 'livepull_push_code_' . get_current_user_id() );
		}
		?>
		<div class="livepull-card" id="livepull-push-live">
			<h2><?php esc_html_e( 'Pushes from staging', 'livepull' ); ?></h2>
			<p><?php esc_html_e( 'Let your staging site send the pages, posts, media, menus and categories you\'ve changed there up to this site. Each item is checked against the client\'s edits here first, everything it changes is backed up, and any push can be undone below.', 'livepull' ); ?></p>
			<?php if ( $code ) : ?>
				<p><strong><?php esc_html_e( 'Push code', 'livepull' ); ?></strong> <?php esc_html_e( '(shown once: copy it now into Push to live on your staging site)', 'livepull' ); ?></p>
				<p class="livepull-copy livepull-copy-big"><input type="password" readonly class="large-text code" value="<?php echo esc_attr( $code ); ?>" aria-label="<?php esc_attr_e( 'Push code', 'livepull' ); ?>"><button type="button" class="button livepull-reveal"><?php esc_html_e( 'Show', 'livepull' ); ?></button><button type="button" class="button button-primary livepull-copy-btn"><?php esc_html_e( 'Copy', 'livepull' ); ?></button></p>
				<p class="description"><?php esc_html_e( 'It lets a site change content here. Treat it like a password.', 'livepull' ); ?></p>
			<?php endif; ?>
			<?php if ( $on ) : ?>
				<p class="livepull-statusline is-ok"><span class="livepull-dot"></span>
					<?php
					$until = LivePull_Push::expires_at( $s );
					if ( $until > time() ) {
						/* translators: %s: how long until pushes switch off */
						$status = sprintf( __( 'Pushes are allowed for another %s.', 'livepull' ), human_time_diff( time(), $until ) );
					} else {
						$status = __( 'Pushes have expired. Allow them again to make a new push code.', 'livepull' );
					}
					echo esc_html( $status );
					?>
				</p>
				<?php if ( ! empty( $s['last_at'] ) ) : ?>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: staging URL, 2: how long ago, 3: IP address */
								__( 'Last push from %1$s %2$s ago%3$s.', 'livepull' ),
								! empty( $s['last_from'] ) ? $s['last_from'] : __( 'an unknown site', 'livepull' ),
								human_time_diff( (int) $s['last_at'] ),
								! empty( $s['last_ip'] ) ? ' (' . $s['last_ip'] . ')' : ''
							)
						);
						?>
					</p>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'livepull_save' ); ?>
					<input type="hidden" name="action" value="livepull_save"><input type="hidden" name="do" value="push_scripts">
					<p><label><input type="checkbox" name="allow_scripts" value="1" <?php checked( LivePull_Push::scripts_allowed() ); ?>>
						<?php esc_html_e( 'Allow scripts and unfiltered HTML in the next push (ticked here, not on staging). Cleared after that push.', 'livepull' ); ?></label>
						<button class="button"><?php esc_html_e( 'Save', 'livepull' ); ?></button></p>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="livepull-inline">
					<?php wp_nonce_field( 'livepull_save' ); ?>
					<input type="hidden" name="action" value="livepull_save"><input type="hidden" name="do" value="push_off">
					<button class="button"><?php esc_html_e( 'Switch pushes off', 'livepull' ); ?></button>
				</form>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'livepull_save' ); ?>
					<input type="hidden" name="action" value="livepull_save"><input type="hidden" name="do" value="push_allow">
					<p><label for="livepull-push-expires"><?php esc_html_e( 'Allow pushes for', 'livepull' ); ?></label>
						<select name="expires" id="livepull-push-expires">
							<option value="1h" selected><?php esc_html_e( '1 hour', 'livepull' ); ?></option>
							<option value="1d"><?php esc_html_e( '1 day', 'livepull' ); ?></option>
							<option value="7d"><?php esc_html_e( '7 days', 'livepull' ); ?></option>
						</select>
						<button class="button button-primary"><?php esc_html_e( 'Allow pushes', 'livepull' ); ?></button></p>
					<p><label><input type="checkbox" name="allow_scripts" value="1">
						<?php esc_html_e( 'Allow scripts and unfiltered HTML in the next push (leave this unticked unless you need them).', 'livepull' ); ?></label></p>
					<p class="description"><?php esc_html_e( 'Pushes are written with your account\'s permissions, but scripts are filtered unless you tick the box above. Allowing them again makes a new push code; the old one stops working. A push code lasts at most 7 days.', 'livepull' ); ?></p>
				</form>
			<?php endif; ?>

			<?php if ( $records ) : ?>
				<h3><?php esc_html_e( 'Recent pushes', 'livepull' ); ?></h3>
				<table class="widefat striped livepull-table"><thead><tr><th><?php esc_html_e( 'When', 'livepull' ); ?></th><th><?php esc_html_e( 'From', 'livepull' ); ?></th><th><?php esc_html_e( 'What happened', 'livepull' ); ?></th><th></th></tr></thead><tbody>
				<?php foreach ( $records as $r ) : ?>
					<?php
					$rep   = isset( $r['report'] ) ? (array) $r['report'] : array();
					$items = array_merge( isset( $rep['created'] ) ? (array) $rep['created'] : array(), isset( $rep['updated'] ) ? (array) $rep['updated'] : array(), isset( $rep['deleted'] ) ? (array) $rep['deleted'] : array() );
					$what  = array(
						'done'   => LivePull_History::summary( array( 'created_count' => count( isset( $rep['created'] ) ? (array) $rep['created'] : array() ), 'updated_count' => count( isset( $rep['updated'] ) ? (array) $rep['updated'] : array() ), 'deleted_count' => count( isset( $rep['deleted'] ) ? (array) $rep['deleted'] : array() ), 'files' => isset( $rep['files'] ) ? (int) $rep['files'] : 0 ) ),
						/* translators: %s: when it was undone */
						'undone' => sprintf( __( 'Undone %s ago', 'livepull' ), isset( $r['undone_at'] ) ? human_time_diff( (int) $r['undone_at'] ) : '' ),
						'failed' => __( 'Stopped and put back: ', 'livepull' ) . ( isset( $r['error'] ) ? $r['error'] : '' ),
						'open'   => __( 'In progress…', 'livepull' ),
					);
					?>
					<tr>
						<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $r['time'] ) ); ?><br><span class="description"><?php echo esc_html( $r['user'] ); ?></span></td>
						<td><?php echo esc_html( preg_replace( '#^https?://#', '', $r['from'] ) ); ?></td>
						<td><?php echo esc_html( isset( $what[ $r['status'] ] ) ? $what[ $r['status'] ] : $r['status'] ); ?>
							<?php if ( $items ) : ?>
								<details class="livepull-menu-links"><summary><?php esc_html_e( 'Items', 'livepull' ); ?></summary><ul><?php foreach ( array_slice( $items, 0, 100 ) as $label ) : ?><li><?php echo esc_html( $label ); ?></li><?php endforeach; ?></ul></details>
							<?php endif; ?>
						</td>
						<td class="livepull-row-actions">
							<?php if ( 'done' === $r['status'] ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="livepull-inline" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Undo this push? Everything it changed goes back exactly as it was, and what it added is removed.', 'livepull' ) ) ); ?>);">
									<?php wp_nonce_field( 'livepull_save' ); ?>
									<input type="hidden" name="action" value="livepull_save"><input type="hidden" name="do" value="push_undo">
									<input type="hidden" name="push" value="<?php echo esc_attr( $r['id'] ); ?>">
									<button class="button"><?php esc_html_e( 'Undo this push', 'livepull' ); ?></button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Staging: the Push to live tab. */
	private static function render_push_local() {
		$remote = LivePull_Pusher::remote();
		?>
		<?php if ( ! $remote ) : ?>
			<div class="livepull-card">
				<h2><?php esc_html_e( 'Push your changes up to live', 'livepull' ); ?></h2>
				<p><?php esc_html_e( 'Send the pages, posts, media, menus and categories you\'ve changed here up to the live site, without touching anything the client changed there. Live checks every item first, backs up everything it changes, and can undo any push.', 'livepull' ); ?></p>
				<ol class="livepull-steps">
					<li><?php self::kses_e( __( 'On the <strong>live</strong> site, open <strong>LivePull</strong> and press <strong>Allow pushes</strong>.', 'livepull' ) ); ?></li>
					<li><?php esc_html_e( 'Copy the push code it shows and paste it here:', 'livepull' ); ?></li>
				</ol>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'livepull_save' ); ?>
					<input type="hidden" name="action" value="livepull_save"><input type="hidden" name="do" value="push_code">
					<p><input type="password" name="push_code" class="large-text code" placeholder="livepullpush1:…" autocomplete="off" aria-label="<?php esc_attr_e( 'Push code', 'livepull' ); ?>"></p>
					<p><button class="button button-primary"><?php esc_html_e( 'Save push code', 'livepull' ); ?></button></p>
				</form>
			</div>
		<?php else : ?>
			<?php $left = LivePull_Pusher::current(); ?>
			<?php if ( $left && time() - (int) ( isset( $left['touched'] ) ? $left['touched'] : 0 ) > LivePull_Puller::LOCK_STALE ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php esc_html_e( 'A push from this site was left unfinished (the page was probably closed part-way). Live puts it back by itself, or you can stop it now.', 'livepull' ); ?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><p>
					<?php wp_nonce_field( 'livepull_save' ); ?>
					<input type="hidden" name="action" value="livepull_save"><input type="hidden" name="do" value="push_stop">
					<button class="button"><?php esc_html_e( 'Stop and put live back', 'livepull' ); ?></button>
				</p></form></div>
			<?php endif; ?>
			<div class="livepull-card">
				<h2><?php esc_html_e( 'Push your changes up to live', 'livepull' ); ?></h2>
				<p><?php esc_html_e( 'See what you\'ve changed here since your last pull, tick what should go up, then push. Anything the client also changed on live is left unticked so their work is never overwritten by accident.', 'livepull' ); ?></p>
				<p><button type="button" class="button button-primary" id="livepull-push-check"><?php esc_html_e( 'Check what to push', 'livepull' ); ?></button></p>
				<div id="livepull-push-list"></div>
				<div id="livepull-push-result"></div>
				<p class="description">
					<?php
					echo esc_html( sprintf( /* translators: %s: live site address */ __( 'Pushing to %s.', 'livepull' ), preg_replace( '#^https?://#', '', $remote['url'] ) ) );
					if ( ! empty( $remote['expires'] ) ) {
						echo ' ' . esc_html( (int) $remote['expires'] > time()
							/* translators: %s: time left */
							? sprintf( __( 'The push code expires in %s.', 'livepull' ), human_time_diff( time(), (int) $remote['expires'] ) )
							: __( 'The push code has expired: allow pushes again on live and paste the new code.', 'livepull' ) );
					}
					?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="livepull-inline">
					<?php wp_nonce_field( 'livepull_save' ); ?>
					<input type="hidden" name="action" value="livepull_save"><input type="hidden" name="do" value="push_forget">
					<button class="button-link"><?php esc_html_e( 'Use a different push code', 'livepull' ); ?></button>
				</form>
			</div>
		<?php endif; ?>
		<?php
	}

	/** The pick list for a push. */
	public static function push_plan_table( array $plan ) {
		$rows = $plan['items'];
		if ( ! empty( $plan['unsaved'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: page titles */
					__( 'Some pages have edits that were only autosaved, not saved: %s. Those edits won\'t be pushed. To include them, open each one, restore the autosave if WordPress asks, click Update (or Publish), then check again.', 'livepull' ),
					implode( ', ', array_map( 'wp_strip_all_tags', (array) $plan['unsaved'] ) )
				)
			) . '</p></div>';
		}
		if ( ! $rows ) {
			echo '<p class="livepull-empty">' . esc_html__( 'Nothing changed here since your last pull, so there\'s nothing to push.', 'livepull' ) . '</p>';
			return;
		}
		// Menus are one row: the menu and its links go together.
		$menus = array();
		$other = array();
		foreach ( $rows as $r ) {
			if ( '' !== $r['menu'] ) {
				$menus[ $r['menu'] ][] = $r;
			} else {
				$other[] = $r;
			}
		}
		// A menu deleted here: the menu and its links are one deletion, unticked like the rest.
		$gone_menu = array();
		foreach ( $other as $i => $r ) {
			if ( 'delete' === $r['action'] && 0 === strpos( $r['key'], 'term:' ) && isset( $menus[ substr( $r['key'], 5 ) ] ) ) {
				$menus[ substr( $r['key'], 5 ) ][] = $r;
				$gone_menu[ substr( $r['key'], 5 ) ] = $r['label'];
				unset( $other[ $i ] );
			}
		}
		$groups = array(
			'new'    => __( 'New here', 'livepull' ),
			'edit'   => __( 'Changed here', 'livepull' ),
			'delete' => __( 'Deleted here (pages go to live\'s Bin; tick to include)', 'livepull' ),
		);
		echo '<table class="widefat livepull-table livepull-push-table"><tbody>';
		foreach ( $groups as $action => $title ) {
			$in = array_filter( $other, function ( $r ) use ( $action ) {
				return $r['action'] === $action;
			} );
			if ( ! $in ) {
				continue;
			}
			echo '<tr class="livepull-push-group"><th colspan="3">' . esc_html( $title ) . '</th></tr>';
			foreach ( $in as $r ) {
				self::push_row( array( $r['key'] ), $r['label'], $r['action'], $r['conflict'], $r['blocked'] );
			}
		}
		if ( $menus ) {
			echo '<tr class="livepull-push-group"><th colspan="3">' . esc_html__( 'Menus', 'livepull' ) . '</th></tr>';
			foreach ( $menus as $sid => $items ) {
				$keys     = wp_list_pluck( $items, 'key' );
				$conflict = (bool) array_filter( wp_list_pluck( $items, 'conflict' ) );
				$links    = array();
				foreach ( $items as $r ) {
					if ( 0 === strpos( $r['key'], 'post:' ) ) {
						$links[] = preg_replace( '/ in the ".*" menu$/', '', $r['label'] ) . ( 'delete' === $r['action'] ? ' ' . __( '(removed)', 'livepull' ) : '' );
					}
				}
				if ( isset( $gone_menu[ $sid ] ) ) {
					/* translators: %s: menu name */
					self::push_row( $keys, sprintf( __( '%s (deleted here, with all its links)', 'livepull' ), $gone_menu[ $sid ] ), 'delete', $conflict, '', array() );
					continue;
				}
				/* translators: %s: menu name */
				$label = sprintf( __( 'Menu "%s"', 'livepull' ), isset( $plan['menus'][ $sid ] ) ? $plan['menus'][ $sid ] : '' );
				self::push_row( $keys, $label, 'menu', $conflict, '', $links );
			}
		}
		echo '</tbody></table>';
		if ( ! empty( $plan['skipped'] ) ) {
			echo '<p class="description">' . esc_html__( 'Not pushed (settings and comments stay separate on each site): ', 'livepull' ) . esc_html( implode( ', ', $plan['skipped'] ) ) . '</p>';
		}
		echo '<p><button type="button" class="button button-primary" id="livepull-push-go">' . esc_html__( 'Push to live', 'livepull' ) . '</button> <span class="livepull-push-count description"></span></p>';
	}

	private static function push_row( array $keys, $label, $action, $conflict, $blocked, array $links = array() ) {
		$checked = ! $conflict && ! $blocked && 'delete' !== $action;
		$note    = $blocked ? $blocked : ( $conflict ? __( 'Changed on live too since your last pull. Left out so the client\'s edit isn\'t lost: pull first, or tick "Replace live\'s version".', 'livepull' ) : '' );
		echo '<tr data-keys="' . esc_attr( implode( ',', $keys ) ) . '"' . ( 1 === count( $keys ) ? ' data-key="' . esc_attr( $keys[0] ) . '"' : '' ) . ( $conflict ? ' class="is-conflict"' : '' ) . '>';
		echo '<td class="check-column"><input type="checkbox" class="livepull-push-pick"' . ( $checked ? ' checked' : '' ) . ( $blocked || $conflict ? ' disabled' : '' ) . ' aria-label="' . esc_attr( $label ) . '"></td>';
		echo '<td>' . esc_html( $label );
		if ( $links ) {
			echo '<details class="livepull-menu-links"><summary>' . esc_html( sprintf( /* translators: %d: number of links */ _n( '%d link changed', '%d links changed', count( $links ), 'livepull' ), count( $links ) ) ) . '</summary><ul>';
			foreach ( $links as $l ) {
				echo '<li>' . esc_html( $l ) . '</li>';
			}
			echo '</ul></details>';
		}
		if ( $note ) {
			echo '<br><span class="description">' . esc_html( $note ) . '</span>';
		}
		echo '</td><td class="livepull-row-actions">';
		if ( $conflict && 1 === count( $keys ) ) {
			echo '<button type="button" class="button-link livepull-compare-btn">' . esc_html__( 'Compare', 'livepull' ) . '</button> ';
		}
		if ( $conflict ) {
			echo '<label><input type="checkbox" class="livepull-push-force"> ' . esc_html__( 'Replace live\'s version', 'livepull' ) . '</label>';
		}
		echo '</td></tr>';
	}

	public static function ajax_push_plan() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$plan = LivePull_Pusher::plan();
		if ( is_wp_error( $plan ) ) {
			wp_send_json_error( array( 'message' => $plan->get_error_message() ) );
		}
		wp_send_json_success( array( 'html' => self::capture( array( __CLASS__, 'push_plan_table' ), $plan ), 'count' => count( $plan['items'] ) ) );
	}

	public static function ajax_push() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
		if ( 'start' === $step ) {
			$state = LivePull_Pusher::start( self::posted_keys( 'keys' ), self::posted_keys( 'force' ) );
		} else {
			$state = LivePull_Pusher::current();
			if ( ! $state ) {
				wp_send_json_error( array( 'message' => __( 'No push is running.', 'livepull' ) ) );
			}
			$state = LivePull_Pusher::step( $state );
		}
		if ( is_wp_error( $state ) ) {
			$data = $state->get_error_data();
			wp_send_json_error( array( 'message' => $state->get_error_message(), 'code' => $state->get_error_code(), 'conflicts' => isset( $data['conflicts'] ) ? $data['conflicts'] : array() ) );
		}
		wp_send_json_success( array(
			'done'     => ! empty( $state['done'] ),
			'phase'    => $state['phase'],
			'progress' => $state['progress'],
			'id'       => $state['id'],
			'report'   => ! empty( $state['done'] ) ? $state['report'] : null,
			'history_html' => ! empty( $state['done'] ) ? self::capture( array( __CLASS__, 'history_table' ), LivePull_History::all() ) : '',
		) );
	}

	/** Local copy connected to live: status line, then tabs. */
	private static function render_local() {
		$tab       = self::current_tab();
		$conflicts = LivePull_Puller::conflicts();
		$history   = LivePull_History::all();
		$tabs      = array(
			'pull'      => __( 'Pull', 'livepull' ),
			'push'      => __( 'Push to live', 'livepull' ),
			'conflicts' => __( 'Conflicts', 'livepull' ),
			'history'   => __( 'History', 'livepull' ),
			'plugins'   => __( 'Plugins', 'livepull' ),
			'copy'      => __( 'Copy everything', 'livepull' ),
			'backups'   => __( 'Backups', 'livepull' ),
			'settings'  => __( 'Settings', 'livepull' ),
		);
		$host = preg_replace( '#^https?://#', '', LivePull_Config::remote() );
		?>
		<div class="livepull-topline">
			<p id="livepull-status" class="livepull-statusline is-loading"><span class="livepull-dot"></span>
				<span class="livepull-status-text"><?php echo esc_html( sprintf( /* translators: %s: live site's address */ __( 'Checking %s…', 'livepull' ), $host ) ); ?></span>
				<button type="button" class="button button-small livepull-fixit" hidden><?php esc_html_e( 'Fix it', 'livepull' ); ?></button>
			</p>
			<div id="livepull-health" class="livepull-health" hidden></div>
		</div>

		<nav class="nav-tab-wrapper livepull-tabs" role="tablist">
			<?php foreach ( $tabs as $id => $label ) : ?>
				<a href="<?php echo esc_url( self::url( array( 'tab' => $id ) ) ); ?>" class="nav-tab <?php echo $tab === $id ? 'nav-tab-active' : ''; ?>" data-tab="<?php echo esc_attr( $id ); ?>" role="tab" aria-selected="<?php echo $tab === $id ? 'true' : 'false'; ?>"><?php echo esc_html( $label ); ?><?php if ( 'conflicts' === $id ) : ?> <span class="livepull-badge" id="livepull-conflict-count" <?php echo $conflicts ? '' : 'hidden'; ?>><?php echo (int) count( $conflicts ); ?></span><?php endif; ?></a>
			<?php endforeach; ?>
		</nav>

		<?php // ---------------------------------------------------------------- Pull ?>
		<section class="livepull-panel" data-panel="pull" <?php echo 'pull' === $tab ? '' : 'hidden'; ?>>
			<?php if ( ! $history && ! get_option( 'livepull_last_pull' ) ) : ?>
				<div class="livepull-firstrun">
					<strong><?php esc_html_e( 'You\'re connected. Here\'s how it works:', 'livepull' ); ?></strong>
					<ol>
						<li><?php self::kses_e( __( '<strong>Check for changes</strong> shows everything that changed on live, with a tick box for each.', 'livepull' ) ); ?></li>
						<li><?php self::kses_e( __( 'Untick anything you don\'t want yet, then <strong>Pull</strong>. A backup is taken first, so you can always undo.', 'livepull' ) ); ?></li>
						<li><?php self::kses_e( __( 'If something changed on live <em>and</em> here, your version is kept and it\'s listed under <strong>Conflicts</strong> for you to decide.', 'livepull' ) ); ?></li>
					</ol>
					<p id="livepull-recording" class="description" hidden></p>
				</div>
			<?php else : ?>
				<p id="livepull-recording" class="description" hidden></p>
			<?php endif; ?>
			<div id="livepull-notices"></div>

			<div class="livepull-actions">
				<button type="button" class="button button-primary button-hero" id="livepull-preview" disabled><?php esc_html_e( 'Check for changes', 'livepull' ); ?></button>
				<button type="button" class="button-link" id="livepull-pull" disabled><?php esc_html_e( 'or pull everything now without checking', 'livepull' ); ?></button>
				<button type="button" class="button-link livepull-danger" id="livepull-cancel" hidden><?php esc_html_e( 'Stop', 'livepull' ); ?></button>
			</div>

			<div id="livepull-progress" class="livepull-progress" hidden>
				<div class="livepull-bar"><span></span></div>
				<p class="livepull-progress-text"></p>
			</div>
			<div id="livepull-result"></div>

			<details class="livepull-advanced">
				<summary><?php esc_html_e( 'More options', 'livepull' ); ?></summary>
				<p>
					<label><input type="checkbox" id="livepull-all"> <?php self::kses_e( __( '<strong>Compare all content with live</strong> (first sync)', 'livepull' ) ); ?></label><br>
					<span class="description"><?php esc_html_e( 'Looks at every post, page, image and category on live, not just changes noted since LivePull was installed there. Your local edits are still kept.', 'livepull' ); ?></span>
				</p>
				<p>
					<label><strong><?php esc_html_e( 'Or catch up from a date', 'livepull' ); ?></strong><br>
					<input type="date" id="livepull-since"></label><br>
					<span class="description"><?php esc_html_e( 'Everything changed on live since that date, for example the day you made this copy.', 'livepull' ); ?></span>
				</p>
				<p>
					<label><input type="checkbox" id="livepull-theirs"> <?php esc_html_e( 'Let live win every conflict', 'livepull' ); ?></label><br>
					<span class="description"><?php esc_html_e( 'Overwrites your local edits wherever live changed the same thing.', 'livepull' ); ?></span>
				</p>
				<p>
					<label><input type="checkbox" id="livepull-redownload"> <?php esc_html_e( 'Download media files again even if they\'re already here', 'livepull' ); ?></label>
				</p>
			</details>

			<details class="livepull-advanced livepull-what">
				<summary><?php esc_html_e( 'What does a pull bring across?', 'livepull' ); ?></summary>
				<?php self::what_gets_pulled(); ?>
			</details>
		</section>

		<?php // ----------------------------------------------------------- Conflicts ?>
 <section class="livepull-panel" data-panel="push" <?php echo 'push' === $tab ? '' : 'hidden'; ?>>
			<?php self::render_push_local(); ?>
		</section>

		<section class="livepull-panel" data-panel="conflicts" <?php echo 'conflicts' === $tab ? '' : 'hidden'; ?>>
			<p class="description"><?php self::kses_e( __( 'These changed on live <em>and</em> here since the last pull. Your version stays until you choose. <strong>Compare</strong> shows the differences side by side.', 'livepull' ) ); ?></p>
			<div id="livepull-conflicts"><?php self::conflicts_table( $conflicts ); ?></div>
			<h3><?php esc_html_e( 'Changed here since the last pull', 'livepull' ); ?></h3>
			<p class="description"><?php esc_html_e( 'If live changes any of these too, you\'ll get a conflict instead of an overwrite.', 'livepull' ); ?></p>
			<div id="livepull-local" data-lazy="1"><p><span class="spinner is-active"></span></p></div>
		</section>

		<?php // ------------------------------------------------------------- History ?>
		<section class="livepull-panel" data-panel="history" <?php echo 'history' === $tab ? '' : 'hidden'; ?>>
			<div id="livepull-history"><?php self::history_table( $history ); ?></div>
			<?php self::recent_changes( false, 'history' ); ?>
		</section>

		<?php // ----------------------------------------------------- Copy everything ?>
		<section class="livepull-panel" data-panel="plugins" <?php echo 'plugins' === $tab ? '' : 'hidden'; ?>>
			<h2><?php esc_html_e( 'Plugins', 'livepull' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Plugins whose version here differs from live, and plugins live has that this site doesn\'t. Tick the ones that should match live and LivePull installs live\'s exact version, and switches it on if it\'s on at live (it never switches plugins off). Free plugins come from WordPress.org; others come from live\'s own files, which you approve on live with one click. Must-use plugins are included (they\'re always on), except your host\'s own ones on live, which belong to live\'s server. Drop-ins such as object-cache.php are never copied.', 'livepull' ); ?></p>
			<p class="description"><?php esc_html_e( 'The version here is zipped first (the last 5 of each plugin are kept in LivePull\'s backups folder, wp-content/uploads/livepull-…/plugin-backups). If installing fails, it\'s put back automatically. To go back later, download that zip by FTP or your host\'s file manager and upload it under Plugins → Add New Plugin → Upload Plugin.', 'livepull' ); ?></p>
			<p><button type="button" class="button" id="livepull-plugins-check"><?php esc_html_e( 'Check plugins', 'livepull' ); ?></button></p>
			<div id="livepull-plugins-list"></div>
			<div id="livepull-plugins-result"></div>
		</section>

		<section class="livepull-panel" data-panel="copy" <?php echo 'copy' === $tab ? '' : 'hidden'; ?>>
			<h2><?php esc_html_e( 'Copy everything from live', 'livepull' ); ?></h2>
			<p><?php self::kses_e( sprintf( /* translators: %s: this site's address */ __( 'Replaces this site\'s <strong>whole database</strong> with a copy of live: posts, pages, menus, settings, Divi Theme Builder and Library, widgets, users and plugin data. Live URLs are switched to <code>%s</code>. Use it to start fresh, or when this copy has drifted too far from live.', 'livepull' ), esc_html( home_url() ) ) ); ?></p>
				<ul class="livepull-bullets">
					<li><?php self::kses_e( __( 'Your current database is backed up first (restore it any time from the <em>Backups</em> tab).', 'livepull' ) ); ?></li>
					<li><?php esc_html_e( 'Nothing here changes until the very end, so you can cancel safely while it runs.', 'livepull' ); ?></li>
					<li><?php esc_html_e( 'Kept as they are here: this site\'s address, its LivePull connection and "Discourage search engines".', 'livepull' ); ?></li>
					<li><?php self::kses_e( __( 'Theme and plugin <em>files</em> aren\'t copied – keep those in Git.', 'livepull' ) ); ?></li>
					<li><?php self::kses_e( __( 'Afterwards, log in with your <strong>live site\'s</strong> username and password.', 'livepull' ) ); ?></li>
				</ul>
				<p><label><input type="checkbox" id="livepull-full-keep" checked> <?php self::kses_e( __( '<strong>Keep my changes on this site</strong> since the last pull (pages, posts, media, menus, categories and comments). They\'re put back after the copy; anything live also changed keeps your version and is listed under <em>Conflicts</em>. Settings (theme, plugin and site settings) come from live.', 'livepull' ) ); ?></label></p>
				<p><label><input type="checkbox" id="livepull-full-files" checked> <?php esc_html_e( 'Also copy the uploads folder (images and other files; only missing or changed files are downloaded)', 'livepull' ); ?></label></p>
				<?php $live_admin = LivePull_Config::remote() ? trailingslashit( LivePull_Config::remote() ) . 'wp-admin/admin.php?page=livepull#livepull-copy-code' : ''; ?>
				<h3><?php esc_html_e( 'Get a grant code from live', 'livepull' ); ?></h3>
				<p class="description"><?php esc_html_e( 'Live has to allow each copy, so nobody can take a copy of its database with the connection key alone. A grant code lasts an hour and works for one copy.', 'livepull' ); ?></p>
				<ol class="livepull-steps">
					<li>
						<?php if ( $live_admin ) : ?>
							<a class="button" href="<?php echo esc_url( $live_admin ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open LivePull on live', 'livepull' ); ?></a>
							<?php esc_html_e( '(opens in a new tab; log in to live if it asks).', 'livepull' ); ?>
						<?php else : ?>
							<?php esc_html_e( 'Log in to your live site and open LivePull in its admin sidebar.', 'livepull' ); ?>
						<?php endif; ?>
					</li>
					<li><?php self::kses_e( __( 'Under <strong>Copy everything from this site</strong>, click <strong>Allow for 1 hour</strong>.', 'livepull' ) ); ?></li>
					<li><?php self::kses_e( __( 'Click <strong>Copy</strong> next to the grant code that appears (it\'s only shown once).', 'livepull' ) ); ?></li>
					<li><?php self::kses_e( __( 'Come back to this tab, paste it below, and click <strong>Copy everything from live</strong>.', 'livepull' ) ); ?></li>
				</ol>
				<p class="description"><?php self::kses_e( __( 'Terminal instead: on live run <code>wp livepull copy-allow</code>, then here run <code>wp livepull clone --grant=&lt;code&gt;</code>.', 'livepull' ) ); ?></p>
				<p><label for="livepull-full-grant"><strong><?php esc_html_e( 'Grant code from live', 'livepull' ); ?></strong></label><br>
				<input type="text" id="livepull-full-grant" class="regular-text code" autocomplete="off" value="<?php echo esc_attr( (string) get_option( 'livepull_full_copy_grant', '' ) ); ?>" placeholder="<?php esc_attr_e( 'Paste the code from live here', 'livepull' ); ?>"></p>
				<p><button type="button" class="button" id="livepull-full-start"><?php esc_html_e( 'Copy everything from live…', 'livepull' ); ?></button>
				<button type="button" class="button-link livepull-danger" id="livepull-full-cancel" hidden><?php esc_html_e( 'Cancel', 'livepull' ); ?></button></p>
				<div id="livepull-full-progress" class="livepull-progress" hidden>
					<div class="livepull-bar"><span></span></div>
					<p class="livepull-progress-text"></p>
				</div>
				<div id="livepull-full-result"></div>
		</section>

		<?php // ------------------------------------------------------------- Backups ?>
		<section class="livepull-panel" data-panel="backups" <?php echo 'backups' === $tab ? '' : 'hidden'; ?>>
			<?php self::backups_table(); ?>
		</section>

		<?php // ------------------------------------------------------------ Settings ?>
		<section class="livepull-panel" data-panel="settings" <?php echo 'settings' === $tab ? '' : 'hidden'; ?>>
			<?php self::render_settings(); ?>
		</section>
		<?php
	}

	private static function what_gets_pulled() {
		$groups = LivePull_Config::groups();
		$defs   = LivePull_Config::optional_groups();
		?>
		<div class="livepull-what-grid">
			<div><strong><?php esc_html_e( 'Every pull', 'livepull' ); ?></strong>
				<ul class="livepull-bullets">
					<li><?php esc_html_e( 'Posts, pages and custom post types (including WooCommerce products)', 'livepull' ); ?></li>
					<li><?php esc_html_e( 'Media library and its files', 'livepull' ); ?></li>
					<li><?php esc_html_e( 'Categories, tags and other taxonomies', 'livepull' ); ?></li>
					<li><?php esc_html_e( 'Custom fields (ACF etc.) and page-builder content', 'livepull' ); ?></li>
					<li><?php esc_html_e( 'Menus and menu locations', 'livepull' ); ?><?php echo LivePull_Config::pull_menus() ? '' : ' <em>' . esc_html__( '(switched off on this site)', 'livepull' ) . '</em>'; ?></li>
					<li><?php esc_html_e( 'Site title, tagline, homepage, posts page, sticky posts, site icon, logo', 'livepull' ); ?></li>
					<?php foreach ( $groups as $g => $on ) : ?>
						<?php if ( $on ) : ?><li><?php echo esc_html( $defs[ $g ]['label'] ); ?></li><?php endif; ?>
					<?php endforeach; ?>
				</ul>
			</div>
			<div>
				<?php if ( in_array( false, $groups, true ) ) : ?>
				<strong><?php esc_html_e( 'Switched off (Settings tab)', 'livepull' ); ?></strong>
				<ul class="livepull-bullets">
					<?php foreach ( $groups as $g => $on ) : ?>
						<?php if ( ! $on ) : ?><li><?php echo esc_html( $defs[ $g ]['label'] ); ?></li><?php endif; ?>
					<?php endforeach; ?>
				</ul>
				<?php endif; ?>
				<strong><?php esc_html_e( 'Only with Copy everything', 'livepull' ); ?></strong>
				<ul class="livepull-bullets">
					<li><?php esc_html_e( 'Theme, Customizer and Divi theme options', 'livepull' ); ?></li>
					<li><?php esc_html_e( 'Widgets and other plugin settings', 'livepull' ); ?></li>
					<li><?php esc_html_e( 'Users', 'livepull' ); ?></li>
				</ul>
				<strong><?php esc_html_e( 'Never', 'livepull' ); ?></strong>
				<ul class="livepull-bullets"><li><?php esc_html_e( 'WooCommerce orders and customers\' sessions', 'livepull' ); ?></li><li><?php esc_html_e( 'Theme and plugin files (keep those in Git)', 'livepull' ); ?></li></ul>
			</div>
		</div>
		<?php
	}

	public static function history_table( array $history ) {
		if ( ! $history ) {
			echo '<p class="livepull-empty">' . esc_html__( 'Nothing yet. Every pull, scheduled pull, full copy and restore will be listed here.', 'livepull' ) . '</p>';
			return;
		}
		$kinds   = array(
			'pull'    => __( 'Pull', 'livepull' ),
			'copy'    => __( 'Copy everything', 'livepull' ),
			'restore' => __( 'Restored a backup', 'livepull' ),
			'push'      => __( 'Pushed to live', 'livepull' ),
			'push-in'   => __( 'Push received', 'livepull' ),
			'push-undo' => __( 'Push undone', 'livepull' ),
			'full-out'  => __( 'Copy everything issued', 'livepull' ),
			'plugins'   => __( 'Plugin matched to live', 'livepull' ),
		);
		$sources = array(
			'scheduled' => __( 'scheduled', 'livepull' ),
			'cli'       => __( 'from the terminal', 'livepull' ),
		);
		$lists   = array(
			'created'   => __( 'New', 'livepull' ),
			'updated'   => __( 'Updated', 'livepull' ),
			'deleted'   => __( 'Deleted', 'livepull' ),
			'conflicts' => __( 'Conflicts', 'livepull' ),
			'held'      => __( 'Held back', 'livepull' ),
			'skipped'   => __( 'Skipped', 'livepull' ),
			'errors'    => __( 'Errors', 'livepull' ),
		);
		echo '<table class="widefat striped livepull-table livepull-history"><thead><tr><th>' . esc_html__( 'When', 'livepull' ) . '</th><th>' . esc_html__( 'What', 'livepull' ) . '</th><th>' . esc_html__( 'Result', 'livepull' ) . '</th></tr></thead><tbody>';
		foreach ( $history as $e ) {
			$what = isset( $kinds[ $e['kind'] ] ) ? $kinds[ $e['kind'] ] : $e['kind'];
			if ( isset( $sources[ $e['source'] ] ) ) {
				$what .= ' (' . $sources[ $e['source'] ] . ')';
			}
			$summary = LivePull_History::summary( $e );
			$details = '';
			foreach ( $lists as $k => $label ) {
				if ( ! empty( $e[ $k ] ) ) {
					$more     = $e[ $k . '_count' ] > count( $e[ $k ] ) ? '<li>' . esc_html( sprintf( /* translators: %d: number of further items */ __( '…and %d more', 'livepull' ), $e[ $k . '_count' ] - count( $e[ $k ] ) ) ) . '</li>' : '';
					$details .= '<p><strong>' . esc_html( $label ) . '</strong></p><ul class="livepull-bullets"><li>' . implode( '</li><li>', array_map( 'esc_html', $e[ $k ] ) ) . '</li>' . $more . '</ul>';
				}
			}
			printf(
				'<tr><td>%1$s<br><span class="description">%2$s</span></td><td>%3$s%4$s</td><td>%5$s</td></tr>',
				esc_html( wp_date( 'D j M, H:i', $e['time'] ) ),
				esc_html( sprintf( /* translators: %s: time span, e.g. "5 mins" */ __( '%s ago', 'livepull' ), human_time_diff( $e['time'] ) ) ) . ( $e['user'] ? ' · ' . esc_html( $e['user'] ) : '' ),
				esc_html( $what ),
				$e['note'] ? '<br><span class="description">' . esc_html( $e['note'] ) . '</span>' : '',
				$details ? '<details><summary>' . esc_html( $summary ) . '</summary>' . $details . '</details>' : esc_html( $summary ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part escaped above.
			);
		}
		echo '</tbody></table>';
	}

	private static function backups_table() {
		$backups = LivePull_Backup::all();
		$latest  = LivePull_Backup::latest();
		?>
		<p class="description"><?php esc_html_e( 'A backup is taken before every pull and every full copy. Restoring one puts this site\'s posts, pages, media library, categories and settings back exactly as they were (and its users too, for a backup taken before a full copy). Downloaded media files stay in the uploads folder.', 'livepull' ); ?></p>
		<?php if ( ! $backups ) : ?>
			<p class="livepull-empty"><?php esc_html_e( 'No backups yet.', 'livepull' ); ?></p>
		<?php else : ?>
		<table class="widefat striped livepull-table"><thead><tr><th><?php esc_html_e( 'Backup taken', 'livepull' ); ?></th><th><?php esc_html_e( 'Size', 'livepull' ); ?></th><th></th></tr></thead><tbody>
		<?php foreach ( array_slice( $backups, 0, 10 ) as $b ) : ?>
			<tr>
				<td><?php echo esc_html( wp_date( 'D j M Y, H:i:s', $b['time'] ) ); ?> <span class="description">(<?php echo esc_html( sprintf( 'copy' === $b['kind'] ? /* translators: %s: time span, e.g. "5 mins" */ __( '%s ago, before a full copy', 'livepull' ) : /* translators: %s: time span, e.g. "5 mins" */ __( '%s ago, before a pull', 'livepull' ), human_time_diff( $b['time'] ) ) ); ?>)</span></td>
				<td><?php echo esc_html( size_format( $b['size'] ) ); ?></td>
				<td class="livepull-row-actions"><button type="button" class="button livepull-restore" data-file="<?php echo esc_attr( $b['name'] ); ?>"><?php esc_html_e( 'Restore', 'livepull' ); ?></button></td>
			</tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php endif; ?>
		<details class="livepull-advanced">
			<summary><?php esc_html_e( 'Where backups are kept', 'livepull' ); ?></summary>
			<p class="description"><?php self::kses_e( sprintf( /* translators: 1: backups folder, 2: latest backup note (may be empty) */ __( 'In <code>%1$s</code>%2$s. You can also restore one from the terminal with <code>wp livepull restore</code>.', 'livepull' ), esc_html( LivePull_Backup::dir() ), $latest ? ' (' . sprintf( /* translators: %s: file name */ __( 'latest: <code>%s</code>', 'livepull' ), esc_html( basename( $latest ) ) ) . ')' : '' ) ); ?></p>
			<?php if ( LivePull_Backup::in_web_root() ) : ?>
				<p class="description"><?php self::kses_e( __( 'Backups are kept in a protected LivePull folder in uploads: it has an unguessable name and deny rules, and each backup file stops if it is ever requested over the web, so it can\'t be downloaded. To keep them somewhere else, add <code>define( \'LIVEPULL_BACKUP_DIR\', \'/a/folder/of/your/choice\' );</code> to wp-config.php.', 'livepull' ) ); ?></p>
			<?php endif; ?>
		</details>
		<?php
	}

	/** The "Share anonymous usage stats" setting (off by default), on the live and the local screen. */
	private static function render_stats_card( $from = '' ) {
		?>
		<div class="livepull-card" id="livepull-stats">
			<h2><?php esc_html_e( 'Share anonymous usage stats', 'livepull' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'livepull_save' ); ?>
				<input type="hidden" name="action" value="livepull_save">
				<input type="hidden" name="do" value="stats">
				<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
				<input type="hidden" name="stats" value="off">
				<p><label><input type="checkbox" name="stats" value="on" <?php checked( LivePull_Stats::enabled() ); ?> <?php disabled( LivePull_Stats::forced_off() ); ?>> <?php esc_html_e( 'Share anonymous usage stats', 'livepull' ); ?></label></p>
				<p class="description"><?php echo esc_html( LivePull_Stats::sentence() ); ?></p>
				<?php if ( LivePull_Stats::forced_off() ) : ?>
					<p class="description"><strong><?php esc_html_e( 'Switched off by LIVEPULL_DISABLE_STATS in wp-config.php.', 'livepull' ); ?></strong></p>
				<?php elseif ( LivePull_Stats::enabled() && LivePull_Stats::last_sent() ) : ?>
					<p class="description"><?php echo esc_html( sprintf( /* translators: %s: time span, e.g. "5 mins" */ __( 'Last sent %s ago.', 'livepull' ), human_time_diff( LivePull_Stats::last_sent() ) ) ); ?></p>
				<?php endif; ?>
				<p><button class="button"<?php disabled( LivePull_Stats::forced_off() ); ?>><?php esc_html_e( 'Save', 'livepull' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	private static function render_settings() {
		$sched  = LivePull_Schedule::settings();
		$next   = LivePull_Schedule::next();
		$groups = LivePull_Config::groups();
		$defs   = LivePull_Config::optional_groups();
		?>
		<div class="livepull-settings">
			<?php if ( LivePull_Quiet::is_copy() ) : ?>
			<div class="livepull-card" id="livepull-quiet">
				<h2><?php esc_html_e( 'Keep this copy quiet', 'livepull' ); ?></h2>
				<p class="description"><?php esc_html_e( 'This is a copy of live, with live\'s plugin settings (especially after Copy everything). So that it doesn\'t act like the live site:', 'livepull' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'livepull_save' ); ?>
					<input type="hidden" name="action" value="livepull_save">
					<input type="hidden" name="do" value="quiet">
					<p><label><input type="checkbox" name="tracking" value="1" <?php checked( LivePull_Quiet::blocking_tracking() ); ?> <?php disabled( defined( 'LIVEPULL_BLOCK_TRACKING' ) ); ?>> <?php esc_html_e( 'Take tracking out of pages (Google Analytics, Tag Manager, ads and social pixels, Hotjar, Clarity and similar), so visits and test orders here don\'t reach the client\'s figures', 'livepull' ); ?></label></p>
					<p><label><input type="checkbox" name="email" value="1" <?php checked( LivePull_Quiet::holding_email() ); ?> <?php disabled( defined( 'LIVEPULL_HOLD_EMAIL' ) ); ?>> <?php esc_html_e( 'Hold outgoing email sent through WordPress (order emails, form notifications, reminders, newsletters sent from the site), so customers never get email from this copy. Held emails are listed below; LivePull\'s own notices still go to you. Services that send by themselves, such as Mailchimp or Klaviyo, aren\'t affected.', 'livepull' ); ?></label></p>
					<p><button class="button"><?php esc_html_e( 'Save', 'livepull' ); ?></button></p>
				</form>
				<?php $held = LivePull_Quiet::held(); ?>
				<?php if ( $held ) : ?>
					<details><summary><?php echo esc_html( sprintf( /* translators: %d: number of emails */ _n( '%d email held', '%d emails held (newest first, last 50)', count( $held ), 'livepull' ), count( $held ) ) ); ?></summary>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'livepull_save' ); ?><input type="hidden" name="action" value="livepull_save"><input type="hidden" name="do" value="quiet_clear"><button class="button button-small"><?php esc_html_e( 'Clear the list', 'livepull' ); ?></button></form>
						<table class="widefat striped livepull-table"><thead><tr><th><?php esc_html_e( 'When', 'livepull' ); ?></th><th><?php esc_html_e( 'To', 'livepull' ); ?></th><th><?php esc_html_e( 'Subject', 'livepull' ); ?></th></tr></thead><tbody>
						<?php foreach ( $held as $h ) : ?>
							<tr><td><?php echo esc_html( sprintf( /* translators: %s: time span */ __( '%s ago', 'livepull' ), human_time_diff( (int) $h['time'] ) ) ); ?></td><td><?php echo esc_html( $h['to'] ); ?></td><td title="<?php echo esc_attr( $h['body'] ); ?>"><?php echo esc_html( $h['subject'] ); ?></td></tr>
						<?php endforeach; ?>
						</tbody></table>
					</details>
				<?php endif; ?>
			</div>
			<?php endif; ?>
			<div class="livepull-card">
				<h2><?php esc_html_e( 'What to pull', 'livepull' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Content, media, menus and the main site settings always come across. These are up to you:', 'livepull' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'livepull_save' ); ?>
					<input type="hidden" name="action" value="livepull_save">
					<input type="hidden" name="do" value="groups">
					<?php foreach ( $defs as $g => $def ) : ?>
						<p><label><input type="checkbox" name="groups[<?php echo esc_attr( $g ); ?>]" value="1" <?php checked( $groups[ $g ] ); ?>> <?php echo esc_html( $def['label'] ); ?></label></p>
					<?php endforeach; ?>
					<p><button class="button"><?php esc_html_e( 'Save', 'livepull' ); ?></button></p>
				</form>
			</div>

			<div class="livepull-card">
				<h2><?php esc_html_e( 'Pull automatically', 'livepull' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'livepull_schedule' ); ?>
					<input type="hidden" name="action" value="livepull_schedule">
					<p><label for="livepull-every"><strong><?php esc_html_e( 'How often', 'livepull' ); ?></strong></label><br>
						<select id="livepull-every" name="every">
							<?php foreach ( LivePull_Schedule::choices() as $k => $label ) : ?>
								<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $sched['every'], $k ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select></p>
					<p><label><input type="checkbox" name="email" value="1" <?php checked( $sched['email'] ); ?>> <?php echo esc_html( sprintf( /* translators: %s: email address */ __( 'Email %s when something came across or needs a decision', 'livepull' ), get_option( 'admin_email' ) ) ); ?></label></p>
					<p><button class="button"><?php esc_html_e( 'Save', 'livepull' ); ?></button></p>
				</form>
				<p class="description">
					<?php esc_html_e( 'Scheduled pulls work like Pull: a backup first, your edits kept, conflicts listed for you.', 'livepull' ); ?>
					<?php if ( 'off' !== $sched['every'] && ! $next ) : ?>
						<br><strong><?php esc_html_e( 'On, but not scheduled yet: it will be put back the next time this site loads a page. If this stays, press Save again.', 'livepull' ); ?></strong>
					<?php endif; ?>
					<?php if ( 'off' !== $sched['every'] && $next ) : ?>
						<br><?php echo esc_html( sprintf( /* translators: %s: date and time */ __( 'Next one: %s.', 'livepull' ), wp_date( 'D j M, H:i', $next ) ) ); ?>
					<?php endif; ?>
					<?php if ( $sched['last_run'] ) : ?>
						<br><?php echo esc_html( sprintf( /* translators: 1: time span, 2: result */ __( 'Last one: %1$s ago (%2$s).', 'livepull' ), human_time_diff( (int) $sched['last_run'] ), $sched['last_result'] ) ); ?>
					<?php endif; ?>
					<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
						<br><strong><?php esc_html_e( 'WordPress\'s scheduler is switched off on this site (DISABLE_WP_CRON), so scheduled pulls only run if a server cron job calls wp-cron.php.', 'livepull' ); ?></strong>
					<?php endif; ?>
				</p>
			</div>

			<?php self::render_stats_card( 'settings' ); ?>

			<div class="livepull-card">
				<h2><?php esc_html_e( 'Connection', 'livepull' ); ?></h2>
				<p><button type="button" class="button livepull-run-health"><?php esc_html_e( 'Check the connection', 'livepull' ); ?></button></p>
				<div class="livepull-health-here"></div>
				<details id="livepull-connection" class="livepull-advanced">
					<summary><?php esc_html_e( 'Change the live site or key', 'livepull' ); ?></summary>
					<?php self::connect_form(); ?>
					<?php if ( ! defined( 'LIVEPULL_REMOTE' ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Disconnect from the live site?', 'livepull' ) ) ); ?>);">
						<?php wp_nonce_field( 'livepull_save' ); ?>
						<input type="hidden" name="action" value="livepull_save">
						<input type="hidden" name="do" value="disconnect">
						<button class="button-link livepull-danger"><?php esc_html_e( 'Disconnect', 'livepull' ); ?></button>
					</form>
					<?php endif; ?>
				</details>
			</div>

			<div class="livepull-card">
				<h2><?php esc_html_e( 'Something not working?', 'livepull' ); ?></h2>
				<p><?php esc_html_e( 'Get the details that help fix it (your site set-up and recent pulls; no passwords or keys) to send with your report.', 'livepull' ); ?></p>
				<p><button type="button" class="button" id="livepull-report"><?php esc_html_e( 'Report a problem', 'livepull' ); ?></button></p>
				<div id="livepull-report-box" hidden>
					<textarea readonly class="large-text code livepull-diagnostics" rows="12"></textarea>
					<p><button type="button" class="button livepull-copy-text"><?php esc_html_e( 'Copy the details', 'livepull' ); ?></button>
					<a class="button button-primary" id="livepull-issue" href="#" target="_blank" rel="noopener"><?php echo esc_html( LivePull_Health::from_github() ? __( 'Open a GitHub issue', 'livepull' ) : __( 'Open the support forum', 'livepull' ) ); ?></a></p>
					<?php
					if ( LivePull_Health::from_github() ) {
						/* translators: %s: live site's address */
						$report_note = __( 'The issue opens with these details filled in. They include your live site\'s address (%s) and its plugins. GitHub issues are public, so remove anything you\'d rather not share, then add what you did and what happened.', 'livepull' );
					} else {
						/* translators: %s: live site's address */
						$report_note = __( 'Paste the details into a new topic. They include your live site\'s address (%s) and its plugins. The forum is public, so remove anything you\'d rather not share, then add what you did and what happened.', 'livepull' );
					}
					?>
					<p class="description"><?php echo esc_html( sprintf( $report_note, (string) wp_parse_url( LivePull_Config::remote(), PHP_URL_HOST ) ) ); ?></p>
				</div>
				<p class="description"><?php self::kses_e( __( 'From the terminal: <code>wp livepull doctor</code>, <code>wp livepull report</code>, <code>wp livepull pull --dry-run</code>.', 'livepull' ) ); ?></p>
			</div>
		</div>
		<?php
		self::render_source( true );
	}

	private static function connect_form() {
		$remote_const = defined( 'LIVEPULL_REMOTE' );
		$key_const    = defined( 'LIVEPULL_REMOTE_SECRET' );
		list( $cur_key, $cur_from ) = LivePull_Config::remote_secret_source();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="livepull-form">
			<?php wp_nonce_field( 'livepull_save' ); ?>
			<input type="hidden" name="action" value="livepull_save">
			<input type="hidden" name="do" value="connect">
			<?php if ( ! $remote_const && ! $key_const ) : ?>
			<p>
				<label for="livepull-code"><strong><?php esc_html_e( 'Connection code', 'livepull' ); ?></strong></label><br>
				<input type="text" id="livepull-code" name="code" class="large-text code" autocomplete="off" placeholder="<?php esc_attr_e( 'livepull1:… – copy it from LivePull on the live site', 'livepull' ); ?>">
				<br><span class="description"><?php esc_html_e( 'Paste this and you\'re done. Or fill in the two fields below instead.', 'livepull' ); ?></span>
			</p>
			<?php endif; ?>
			<p>
				<label for="livepull-remote"><strong><?php esc_html_e( 'Live site URL', 'livepull' ); ?></strong></label><br>
				<input type="url" id="livepull-remote" name="remote" class="regular-text" placeholder="https://www.example.co.uk"
					value="<?php echo esc_attr( LivePull_Config::remote() ); ?>" <?php disabled( $remote_const ); ?>>
				<?php if ( $remote_const ) : ?><br><span class="description"><?php esc_html_e( 'Set in wp-config.php (LIVEPULL_REMOTE).', 'livepull' ); ?></span><?php endif; ?>
			</p>
			<p>
				<label for="livepull-key"><strong><?php esc_html_e( 'Live site\'s LivePull key', 'livepull' ); ?></strong></label><br>
				<input type="password" id="livepull-key" name="remote_key" class="regular-text code" autocomplete="off"
					placeholder="<?php echo esc_attr( $cur_key ? __( 'Paste a new key to replace it', 'livepull' ) : __( 'Paste from LivePull on the live site', 'livepull' ) ); ?>" <?php disabled( $key_const ); ?>>
				<?php if ( $cur_key ) : ?><br><span class="description"><?php esc_html_e( 'Currently using the key ending', 'livepull' ); ?> <code><?php echo esc_html( LivePull_Config::key_hint( $cur_key ) ); ?></code> (<?php echo esc_html( $cur_from ); ?>).</span><?php endif; ?>
			</p>
			<?php if ( ! $remote_const || ! $key_const ) : ?>
				<p><button class="button button-primary"><?php echo esc_html( LivePull_Config::remote() ? __( 'Save', 'livepull' ) : __( 'Save and connect', 'livepull' ) ); ?></button></p>
			<?php endif; ?>
		</form>
		<?php
	}

	public static function conflicts_table( array $conflicts ) {
		if ( ! $conflicts ) {
			echo '<p class="livepull-empty">No conflicts.</p>';
			return;
		}
		printf( '<table class="widefat striped livepull-table"><thead><tr><th>%s</th><th>%s</th><th></th></tr></thead><tbody>', esc_html__( 'Item', 'livepull' ), esc_html__( 'What happened', 'livepull' ) );

		// A menu and its links are one decision: show them as one row per menu.
		$menus = array();
		foreach ( $conflicts as $key => $c ) {
			$menu_id = 0;
			if ( ! empty( $c['local_id'] ) && 0 === strpos( $key, 'post:' ) && 'nav_menu_item' === get_post_type( (int) $c['local_id'] ) ) {
				$ids     = wp_get_object_terms( (int) $c['local_id'], 'nav_menu', array( 'fields' => 'ids' ) );
				$menu_id = is_array( $ids ) && $ids ? (int) $ids[0] : 0;
			} elseif ( ! empty( $c['local_id'] ) && 0 === strpos( $key, 'term:' ) ) {
				$t       = get_term( (int) $c['local_id'] );
				$menu_id = $t && ! is_wp_error( $t ) && 'nav_menu' === $t->taxonomy ? (int) $t->term_id : 0;
			}
			if ( $menu_id ) {
				$menus[ $menu_id ][ $key ] = $c;
				unset( $conflicts[ $key ] );
			}
		}
		foreach ( $menus as $menu_id => $items ) {
			$menu  = get_term( $menu_id );
			$name  = $menu && ! is_wp_error( $menu ) ? $menu->name : __( '(menu)', 'livepull' );
			$links = array();
			foreach ( $items as $key => $c ) {
				if ( 0 === strpos( $key, 'post:' ) ) {
					$l       = LivePull_Importer::display_label( $key, $c['local_id'], $c['label'] );
					$links[] = preg_replace( '/ in the ".*" menu$/', '', $l );
				}
			}
			$what = $links
				? sprintf( /* translators: %d: number of links */ _n( 'The menu and %d of its links', 'The menu and %d of its links', count( $links ), 'livepull' ), count( $links ) )
				: __( 'The menu', 'livepull' );
			printf(
				'<tr data-key="%1$s"><td><a href="%2$s">%3$s</a><details class="livepull-menu-links"><summary>%4$s</summary><ul>%5$s</ul></details></td><td>%6$s%9$s</td><td class="livepull-row-actions"><button type="button" class="button livepull-take">%7$s</button> <button type="button" class="button-link livepull-keep">%8$s</button></td></tr>',
				esc_attr( implode( ',', array_keys( $items ) ) ),
				esc_url( admin_url( 'nav-menus.php?action=edit&menu=' . $menu_id ) ),
				esc_html( sprintf( /* translators: %s: menu name */ __( 'Menu "%s"', 'livepull' ), $name ) ),
				esc_html( $what ),
				wp_kses( implode( '', array_map( function ( $l ) { return '<li>' . esc_html( $l ) . '</li>'; }, $links ) ), array( 'li' => array() ) ),
				esc_html__( 'Changed on live and on this site. Use live\'s menu, or keep yours.', 'livepull' ),
				esc_html__( 'Use live menu', 'livepull' ),
				esc_html__( 'Keep mine', 'livepull' ),
				self::who_html( LivePull_Puller::who_when( self::menu_who( $items ) ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in who_html().
			);
		}

		foreach ( $conflicts as $key => $c ) {
			$edit = '';
			if ( ! empty( $c['local_id'] ) ) {
				if ( 0 === strpos( $key, 'term:' ) ) {
					$edit = get_edit_term_link( (int) $c['local_id'] );
				} elseif ( 0 === strpos( $key, 'comment:' ) ) {
					$edit = get_edit_comment_link( (int) $c['local_id'] );
				} elseif ( 0 === strpos( $key, 'post:' ) ) {
					$edit = get_edit_post_link( (int) $c['local_id'], 'raw' );
				}
			}
			printf(
				'<tr data-key="%1$s"><td>%2$s</td><td>%3$s%7$s</td><td class="livepull-row-actions"><button type="button" class="button-link livepull-compare-btn">%6$s</button> <button type="button" class="button livepull-take">%4$s</button> <button type="button" class="button-link livepull-keep">%5$s</button></td></tr>',
				esc_attr( $key ),
				$edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( LivePull_Importer::display_label( $key, isset( $c['local_id'] ) ? $c['local_id'] : 0, $c['label'] ) ) . '</a>' : esc_html( LivePull_Importer::display_label( $key, isset( $c['local_id'] ) ? $c['local_id'] : 0, $c['label'] ) ),
				esc_html( ucfirst( str_replace( 'AND changed locally', 'and on this site', $c['reason'] ) ) ),
				esc_html__( 'Use live version', 'livepull' ),
				esc_html__( 'Keep mine', 'livepull' ),
				esc_html__( 'Compare', 'livepull' ),
				self::who_html( LivePull_Puller::who_when( $c ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in who_html().
			);
		}
		echo '</tbody></table>';
	}

	/** "Last changed on live by … on …", under what happened. */
	private static function who_html( $who ) {
		return '' !== $who ? '<br><span class="description livepull-who">' . esc_html( $who ) . '</span>' : '';
	}

	/** A menu and its links are one row: the latest change to any of them. */
	private static function menu_who( array $items ) {
		$last = array( 'at' => -1 );
		foreach ( $items as $c ) {
			$last = ( isset( $c['at'] ) ? (int) $c['at'] : 0 ) > $last['at'] ? $c + array( 'at' => 0 ) : $last;
		}
		return array( 'gone' => false ) + $last; // One link deleted isn't the menu deleted.
	}

	/** "Let other sites pull from this one" (shown on live, and folded away on local). */
	private static function render_source( $collapsed, $title = '' ) {
		$secret = LivePull_Config::secret();
		$const  = defined( 'LIVEPULL_SECRET' );
		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE source = 'local'", LivePull_Config::table() ) );
		?>
		<div class="livepull-card">
			<?php if ( $collapsed ) : ?><details><summary><h2><?php echo esc_html( $title ? $title : __( 'Let other sites pull from this one', 'livepull' ) ); ?></h2></summary><?php else : ?>
			<h2><?php esc_html_e( 'Is this the live site?', 'livepull' ); ?></h2>
			<p><?php self::kses_e( __( 'Nothing else to set up here. Copy the connection code into <strong>LivePull</strong> on your local site.', 'livepull' ) ); ?></p>
			<?php endif; ?>

			<?php if ( strlen( $secret ) >= 32 ) : ?>
			<p><label><strong><?php esc_html_e( 'Connection code', 'livepull' ); ?></strong></label><br>
				<span class="livepull-copy"><input type="password" readonly class="large-text code" value="<?php echo esc_attr( self::make_code() ); ?>"><button type="button" class="button livepull-reveal"><?php esc_html_e( 'Show', 'livepull' ); ?></button><button type="button" class="button button-primary livepull-copy-btn"><?php esc_html_e( 'Copy', 'livepull' ); ?></button></span>
				<br><span class="description"><?php esc_html_e( 'Contains this site\'s address and key. Treat it like a password.', 'livepull' ); ?></span></p>
			<details class="livepull-sub"><summary><?php esc_html_e( 'Or copy the address and key separately', 'livepull' ); ?></summary>
			<?php endif; ?>

			<p><label><strong><?php esc_html_e( 'Site URL', 'livepull' ); ?></strong></label><br>
				<span class="livepull-copy"><input type="text" readonly class="regular-text code" value="<?php echo esc_attr( home_url() ); ?>"><button type="button" class="button livepull-copy-btn"><?php esc_html_e( 'Copy', 'livepull' ); ?></button></span></p>

			<p><label><strong><?php esc_html_e( 'LivePull key', 'livepull' ); ?></strong></label><br>
			<?php if ( strlen( $secret ) >= 32 ) : ?>
				<span class="livepull-copy"><input type="password" readonly class="regular-text code livepull-secret" value="<?php echo esc_attr( $secret ); ?>"><button type="button" class="button livepull-reveal"><?php esc_html_e( 'Show', 'livepull' ); ?></button><button type="button" class="button livepull-copy-btn"><?php esc_html_e( 'Copy', 'livepull' ); ?></button></span>
				<br><span class="description"><?php esc_html_e( 'Ends in', 'livepull' ); ?> <code><?php echo esc_html( LivePull_Config::key_hint( $secret ) ); ?></code><?php echo $const ? ' · set in wp-config.php (LIVEPULL_SECRET)' : ''; ?>.</span>
			<?php else : ?>
				<span class="description"><?php esc_html_e( 'No key yet.', 'livepull' ); ?></span>
			<?php endif; ?>
			</p>
			<?php if ( strlen( $secret ) >= 32 ) : ?></details><?php endif; ?>

			<?php if ( ! $const ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" <?php echo strlen( $secret ) >= 32 ? 'onsubmit="return confirm(\'Generate a new key? Local sites using the old key will stop connecting until you paste the new one in.\');"' : ''; ?>>
				<?php wp_nonce_field( 'livepull_save' ); ?>
				<input type="hidden" name="action" value="livepull_save">
				<input type="hidden" name="do" value="generate">
				<button class="button <?php echo strlen( $secret ) >= 32 ? '' : 'button-primary'; ?>"><?php echo esc_html( strlen( $secret ) >= 32 ? __( 'Generate a new key', 'livepull' ) : __( 'Generate key', 'livepull' ) ); ?></button>
			</form>
			<?php endif; ?>

			<?php
			$perm  = LivePull_Full::permission();
			$grant = get_transient( 'livepull_full_grant_' . get_current_user_id() );
			if ( $grant ) {
				delete_transient( 'livepull_full_grant_' . get_current_user_id() );
			}
			?>
			<div class="livepull-inline-form" id="livepull-copy-code">
				<strong><?php esc_html_e( 'Copy everything from this site:', 'livepull' ); ?></strong>
				<?php if ( 'always' === $perm ) : ?>
					<span class="livepull-pill is-on"><?php esc_html_e( 'Allowed (wp-config.php)', 'livepull' ); ?></span>
				<?php elseif ( 'off' === $perm ) : ?>
					<span class="livepull-pill"><?php esc_html_e( 'Off', 'livepull' ); ?></span>
				<?php else : ?>
					<span class="livepull-pill is-on"><?php esc_html_e( 'Allowed for', 'livepull' ); ?> <?php echo esc_html( human_time_diff( time(), time() + (int) $perm ) ); ?></span>
				<?php endif; ?>
				<br><span class="description"><?php esc_html_e( 'Lets a site with the connection key and a grant code download this site\'s whole database (including users and plugin settings) and uploads. Normal pulls don\'t need this. To copy everything to your local site: click Allow for 1 hour, click Copy next to the grant code, then paste it under Copy everything on your local site. The code works for one copy, within the hour.', 'livepull' ); ?></span>
				<?php if ( $grant ) : ?>
					<div class="notice notice-success inline"><p><strong><?php esc_html_e( 'Your grant code is ready.', 'livepull' ); ?></strong> <?php esc_html_e( 'Click Copy, go back to your local site\'s LivePull (Copy everything tab), paste it into "Grant code from live" and click Copy everything from live. It\'s only shown once: if you lose it, click Allow for 1 hour again for a new one.', 'livepull' ); ?></p></div>
					<p class="livepull-copy livepull-copy-big"><input type="password" readonly class="large-text code" value="<?php echo esc_attr( $grant ); ?>" aria-label="<?php esc_attr_e( 'Grant code', 'livepull' ); ?>"><button type="button" class="button livepull-reveal"><?php esc_html_e( 'Show', 'livepull' ); ?></button><button type="button" class="button button-primary livepull-copy-btn"><?php esc_html_e( 'Copy', 'livepull' ); ?></button></p>
				<?php endif; ?>
				<?php if ( ! defined( 'LIVEPULL_ALLOW_FULL_COPY' ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="livepull-perm-buttons">
					<?php wp_nonce_field( 'livepull_save' ); ?>
					<input type="hidden" name="action" value="livepull_save">
					<input type="hidden" name="do" value="fullcopy">
					<button class="button <?php echo 'off' === $perm ? 'button-primary' : ''; ?>" name="allow" value="hour"><?php esc_html_e( 'Allow for 1 hour', 'livepull' ); ?></button>
					<?php if ( 'off' !== $perm ) : ?><button class="button-link livepull-danger" name="allow" value="off"><?php esc_html_e( 'Switch off', 'livepull' ); ?></button><?php endif; ?>
				</form>
				<?php endif; ?>
			</div>
			<p class="description"><?php echo esc_html( sprintf( /* translators: %d: number of changes */ __( 'Changes recorded on this site: %d. Pulling never changes this site\'s content or settings; the key only allows reading.', 'livepull' ), (int) $count ) ); ?></p>
			<?php if ( $collapsed ) : ?></details><?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Change log: what changed on this site, when and by whom, newest first, with a link to
	 * WordPress's own before/after view for pages and posts. Can be narrowed to one person.
	 */
	private static function recent_changes( $open_by_default = false, $tab = '' ) {
		global $wpdb;
		$per   = 50;
		$by    = isset( $_GET['lp_by'] ) ? max( 0, (int) $_GET['lp_by'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filters and paging.
		$page  = isset( $_GET['lp_log'] ) ? max( 1, (int) $_GET['lp_log'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filters and paging.
		$kind  = isset( $_GET['lp_kind'] ) ? sanitize_key( wp_unslash( $_GET['lp_kind'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filters and paging.
		$kind  = in_array( $kind, array( 'content', 'site' ), true ) ? $kind : '';
		$open  = $open_by_default || isset( $_GET['lp_by'] ) || isset( $_GET['lp_log'] ) || '' !== $kind; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filters and paging.
		$table = LivePull_Config::table();
		$since = (string) get_option( 'livepull_users_since', '' );
		// Content changes (source "local") and site events (plugins, logins, settings: source "event").
		$src_a = 'site' === $kind ? LivePull_Activity::SOURCE : 'local';
		$src_b = 'content' === $kind ? 'local' : LivePull_Activity::SOURCE;
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE source IN ( %s, %s ) AND ( %d = 0 OR user_id = %d ) ORDER BY id DESC LIMIT %d OFFSET %d', $table, $src_a, $src_b, $by, $by, $per + 1, ( $page - 1 ) * $per ) );
		$more  = count( (array) $rows ) > $per;
		$rows  = array_slice( (array) $rows, 0, $per );
		$people = get_transient( 'livepull_log_people' );
		if ( ! is_array( $people ) ) {
			$people = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM %i WHERE source IN ( %s, %s ) AND user_id > 0 LIMIT 200', $table, 'local', LivePull_Activity::SOURCE ) );
			set_transient( 'livepull_log_people', $people, 5 * MINUTE_IN_SECONDS );
		}

		echo '<details id="livepull-log" class="livepull-recent"' . ( $open ? ' open' : '' ) . '><summary><strong>' . esc_html__( 'Change log: what happened on this site, and who did it', 'livepull' ) . '</strong></summary>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="livepull-log-filter"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">' . ( $tab ? '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">' : '' );
		echo '<label>' . esc_html__( 'Show', 'livepull' ) . ' <select name="lp_kind" class="livepull-autosubmit">';
		foreach ( array( '' => __( 'everything', 'livepull' ), 'content' => __( 'content changes', 'livepull' ), 'site' => __( 'plugins, themes, logins, users and settings', 'livepull' ) ) as $v => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $v ), selected( $kind, $v, false ), esc_html( $label ) );
		}
		echo '</select></label> ';
		if ( $people ) {
			echo '<label>' . esc_html__( 'by', 'livepull' ) . ' <select name="lp_by" class="livepull-autosubmit"><option value="0">' . esc_html__( 'everyone', 'livepull' ) . '</option>';
			foreach ( $people as $uid ) {
				$name = LivePull_Rest::user_name( (int) $uid );
				printf( '<option value="%d"%s>%s</option>', (int) $uid, selected( $by, (int) $uid, false ), esc_html( '' !== $name ? $name : __( '(user deleted)', 'livepull' ) . ' #' . (int) $uid ) );
			}
			echo '</select></label>';
		}
		echo ' <noscript><button class="button">' . esc_html__( 'Show', 'livepull' ) . '</button></noscript></form>';
		if ( ! $rows ) {
			echo '<p class="livepull-empty">' . esc_html( $by || '' !== $kind ? __( 'Nothing recorded for this choice.', 'livepull' ) : __( 'None yet. Edit something and it will appear here.', 'livepull' ) ) . '</p></details>';
			return;
		}
		printf(
			'<table class="widefat striped livepull-table"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th><th></th></tr></thead><tbody>',
			esc_html__( 'When', 'livepull' ),
			esc_html__( 'Who', 'livepull' ),
			esc_html__( 'Item', 'livepull' ),
			esc_html__( 'Change', 'livepull' )
		);
		foreach ( $rows as $r ) {
			$link  = '';
			$gone  = false; // The item isn't here any more (so its recorded name is used).
			$event = LivePull_Activity::SOURCE === $r->source;
			if ( $event ) {
				list( $item, $event_text ) = LivePull_Activity::describe( $r );
			} elseif ( 'option' === $r->object_type ) {
				$n    = LivePull_Importer::option_name( $r->sync_id );
				$item = 0 === strpos( $n, 'theme_mods_' ) ? __( 'Setting: menu locations / logo', 'livepull' ) : sprintf( /* translators: %s: option name */ __( 'Setting: %s', 'livepull' ), $n );
			} elseif ( 'comment' === $r->object_type ) {
				$cm   = get_comment( (int) $r->object_id );
				$gone = ! $cm;
				$item = $cm ? sprintf( /* translators: 1: commenter, 2: post title */ __( 'comment by %1$s on "%2$s"', 'livepull' ), $cm->comment_author, get_the_title( $cm->comment_post_ID ) ) : ( (int) $r->object_id ? sprintf( /* translators: %d: comment ID */ __( 'comment #%d (no longer here)', 'livepull' ), $r->object_id ) : __( 'a comment that\'s no longer here', 'livepull' ) );
			} elseif ( 'term' === $r->object_type ) {
				$t    = get_term( (int) $r->object_id );
				$gone = ! $t || is_wp_error( $t );
				$item = ( $t && ! is_wp_error( $t ) ) ? self::type_word( $t->taxonomy ) . ' "' . $t->name . '"' : ( (int) $r->object_id ? sprintf( /* translators: %d: term ID */ __( 'category or tag #%d (no longer here)', 'livepull' ), $r->object_id ) : __( 'a category or tag that\'s no longer here', 'livepull' ) );
			} else {
				$p    = (int) $r->object_id ? get_post( (int) $r->object_id ) : null;
				$gone = ! $p;
				$pn   = $p ? LivePull_Logger::post_name( $p ) : '';
				$item = $p ? self::type_word( $p->post_type ) . ' "' . ( '' !== $pn ? $pn : '#' . $p->ID ) . '"' : ( (int) $r->object_id ? sprintf( /* translators: %d: post ID */ __( 'item #%d (no longer here)', 'livepull' ), $r->object_id ) : __( 'an item that\'s no longer here', 'livepull' ) );
				if ( $p && 'delete' !== $r->action ) {
					$link = self::revision_link( (int) $p->ID, (string) $r->created_at );
				}
			}
			$notes = ! $event && isset( $r->detail ) && '' !== (string) $r->detail ? explode( '|', (string) $r->detail ) : array();
			$was   = self::was_label( $notes );
			if ( '' !== $was && ( 'delete' === $r->action || $gone ) ) {
				$item = $was; // What it was when it changed (it isn't here to look up any more).
			}
			$who  = (int) $r->user_id ? LivePull_Rest::user_name( (int) $r->user_id ) : '';
			$when = strtotime( $r->created_at . ' UTC' );
			if ( ! (int) $r->user_id && $event ) {
				$who = 'login_fail' === $r->action ? __( 'someone not logged in', 'livepull' ) : __( 'automatic', 'livepull' );
			} elseif ( ! (int) $r->user_id ) {
				// Before 1.6.0 nobody was recorded; since then, 0 means a scheduled task or the terminal.
				$who = $since && $r->created_at >= $since ? __( 'automatic', 'livepull' ) : __( 'not recorded', 'livepull' );
			} elseif ( '' === $who ) {
				$who = __( '(user deleted)', 'livepull' );
			}
			printf(
				'<tr><td title="%s">%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_attr( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $when ) ),
				esc_html( sprintf( /* translators: %s: time span, e.g. "5 mins" */ __( '%s ago', 'livepull' ), human_time_diff( $when ) ) ),
				esc_html( $who ),
				esc_html( $item ),
				esc_html( $event ? $event_text : self::change_text( (string) $r->action, $notes ) ),
				$link ? '<a href="' . esc_url( $link ) . '">' . esc_html__( 'See what changed', 'livepull' ) . '</a>' : wp_kses(
					self::put_back_button( $r, $tab, $item ),
					array(
						'form'   => array( 'method' => true, 'action' => true, 'class' => true ),
						'input'  => array( 'type' => true, 'name' => true, 'value' => true, 'id' => true ),
						'button' => array( 'class' => true, 'data-confirm' => true ),
					)
				)
			);
		}
		echo '</tbody></table>';
		$nav = array();
		if ( $page > 1 ) {
			$nav[] = '<a href="' . esc_url( self::url( array_filter( array( 'tab' => $tab, 'lp_kind' => $kind, 'lp_by' => $by, 'lp_log' => $page - 1 ) ) ) ) . '">' . esc_html__( '← Newer', 'livepull' ) . '</a>';
		}
		if ( $more ) {
			$nav[] = '<a href="' . esc_url( self::url( array_filter( array( 'tab' => $tab, 'lp_kind' => $kind, 'lp_by' => $by, 'lp_log' => $page + 1 ) ) ) ) . '">' . esc_html__( 'Older →', 'livepull' ) . '</a>';
		}
		if ( $nav ) {
			echo '<p>' . wp_kses( implode( ' · ', $nav ), array( 'a' => array( 'href' => array() ) ) ) . '</p>';
		}
		echo '<p class="description">';
		self::kses_e( __( 'Who made each change is recorded from LivePull 1.6.0 on: "not recorded" means it was made before that, "automatic" means no logged-in editor made it (a scheduled task, the terminal, or a visitor, for example an order changing stock). What changed is listed from LivePull 1.6.1 on; older changes just say "added/edited". Plugins, themes, logins, users and settings are listed from 1.6.1 on too, and are never pulled or pushed. "See what changed" opens WordPress\'s own before-and-after view of that edit (pages and posts with revisions switched on).', 'livepull' ) );
		if ( 'history' !== $tab ) {
			echo ' ';
			self::kses_e( __( 'Not seeing an edit here? Then LivePull doesn\'t track that kind of change (for example theme/Customizer options, widgets, or plugin settings; templates, forms and comments only when the local site has them switched on) – use <em>Copy everything from live</em> on your local site to bring those across.', 'livepull' ) );
		}
		echo '</p>';
		echo '</details>';
	}

	/**
	 * WordPress's revision comparison for the edit made at this time: the revision saved closest
	 * to it (within two minutes). Empty if there's none (e.g. revisions are switched off).
	 *
	 * @param int    $post_id Post.
	 * @param string $at      When the change was recorded (UTC, Y-m-d H:i:s).
	 * @return string
	 */
	/**
	 * What an item was, from the note kept with its change ("was:type:title" or "label:…"), or ''.
	 *
	 * @param string[] $notes Notes from the change's detail column.
	 * @return string
	 */
	private static function was_label( array $notes ) {
		foreach ( array_reverse( $notes ) as $n ) {
			if ( 0 === strpos( $n, 'label:' ) ) {
				return substr( $n, 6 );
			}
			if ( 0 === strpos( $n, 'was:' ) ) {
				$p = explode( ':', substr( $n, 4 ), 2 );
				return self::type_word( $p[0] ) . ' "' . ( isset( $p[1] ) && '' !== $p[1] ? $p[1] : __( '(no title)', 'livepull' ) ) . '"';
			}
		}
		return '';
	}

	/**
	 * The "Put back" button for a change log row that can be undone (already escaped), or ''.
	 *
	 * @param object $r    Log row.
	 * @param string $tab  Tab the log is on.
	 * @param string $item What it was, for the confirmation.
	 * @return string
	 */
	private static function put_back_button( $r, $tab, $item ) {
		if ( ! LivePull_Undo::can( $r ) ) {
			return '';
		}
		/* translators: %s: what will be put back */
		$ask = sprintf( __( 'Put back %s as it was before this change?', 'livepull' ), $item );
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="livepull-undo">'
			. wp_nonce_field( 'livepull_save', '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="livepull_save"><input type="hidden" name="do" value="undo">'
			. '<input type="hidden" name="row" value="' . (int) $r->id . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">'
			. '<button class="button button-small" data-confirm="' . esc_attr( $ask ) . '">' . esc_html__( 'Put back', 'livepull' ) . '</button></form>';
	}

	/** A content type or taxonomy in plain words ("menu item", "menu", "category"), else its own name. */
	private static function type_word( $type ) {
		$words = array(
			'nav_menu_item' => __( 'menu item', 'livepull' ),
			'nav_menu'      => __( 'menu', 'livepull' ),
			'category'      => __( 'category', 'livepull' ),
			'post_tag'      => __( 'tag', 'livepull' ),
			'wp_block'      => __( 'pattern', 'livepull' ),
		);
		return isset( $words[ $type ] ) ? $words[ $type ] : (string) $type;
	}

	/**
	 * A change in words for the change log: "added", "deleted", or "edited: title, content, SEO title".
	 *
	 * @param string   $action 'upsert' or 'delete'.
	 * @param string[] $notes  Notes recorded with the change (empty for changes before 1.6.1).
	 * @return string
	 */
	public static function change_text( $action, array $notes ) {
		if ( 'delete' === $action ) {
			foreach ( $notes as $n ) {
				if ( 0 === strpos( $n, 'items:' ) && (int) substr( $n, 6 ) ) {
					/* translators: %d: number of links in the deleted menu */
					return sprintf( _n( 'deleted (with its %d link)', 'deleted (with its %d links)', (int) substr( $n, 6 ), 'livepull' ), (int) substr( $n, 6 ) );
				}
			}
			return in_array( 'kept', $notes, true ) ? __( 'deleted (your deletion, kept through Copy everything)', 'livepull' ) : __( 'deleted', 'livepull' );
		}
		$what = array();
		foreach ( $notes as $n ) {
			if ( 0 === strpos( $n, 'meta:_' ) && in_array( 'meta:' . substr( $n, 6 ), $notes, true ) ) {
				continue; // ACF's hidden twin ("_hero" says which field "hero" is): "hero" is enough.
			}
			$t = self::note_text( $n );
			if ( '' !== $t && ! in_array( $t, $what, true ) ) {
				$what[] = $t;
			}
		}
		if ( in_array( 'added', $notes, true ) ) {
			return __( 'added', 'livepull' );
		}
		if ( in_array( 'status:trash', $notes, true ) ) {
			return __( 'moved to the Bin', 'livepull' ); // WordPress's own Bin bookkeeping isn't worth listing.
		}
		if ( in_array( 'status:restored', $notes, true ) ) {
			return __( 'restored from the Bin', 'livepull' );
		}
		if ( in_array( 'restored', $notes, true ) ) {
			return __( 'put back from the change log', 'livepull' );
		}
		if ( in_array( 'kept', $notes, true ) ) {
			return __( 'edited (your change, kept through Copy everything)', 'livepull' );
		}
		if ( ! $notes ) {
			return __( 'added/edited', 'livepull' ); // Recorded before LivePull noted what changed.
		}
		/* translators: %s: list of what changed, e.g. "title, content" */
		return $what ? sprintf( __( 'edited: %s', 'livepull' ), implode( ', ', $what ) ) : __( 'edited', 'livepull' );
	}

	/** One note in words (custom fields by name; LivePull's own markers say nothing). */
	private static function note_text( $n ) {
		$core = array(
			'title'    => __( 'title', 'livepull' ),
			'content'  => __( 'content', 'livepull' ),
			'excerpt'  => __( 'excerpt', 'livepull' ),
			'slug'     => __( 'address (slug)', 'livepull' ),
			'date'     => __( 'date', 'livepull' ),
			'parent'   => __( 'parent page', 'livepull' ),
			'order'    => __( 'order', 'livepull' ),
			'author'   => __( 'author', 'livepull' ),
			'password' => __( 'password', 'livepull' ),
			'comments' => __( 'comments on/off', 'livepull' ),
			'…'        => '…',
		);
		if ( isset( $core[ $n ] ) ) {
			return $core[ $n ];
		}
		if ( 0 === strpos( $n, 'status:' ) ) {
			$st = substr( $n, 7 );
			$by = array( 'publish' => __( 'published', 'livepull' ), 'draft' => __( 'made a draft', 'livepull' ), 'pending' => __( 'sent for review', 'livepull' ), 'private' => __( 'made private', 'livepull' ), 'future' => __( 'scheduled', 'livepull' ), 'trash' => __( 'moved to the Bin', 'livepull' ) );
			/* translators: %s: post status */
			return isset( $by[ $st ] ) ? $by[ $st ] : sprintf( __( 'status: %s', 'livepull' ), $st );
		}
		if ( 0 === strpos( $n, 'terms:' ) ) {
			$tax = get_taxonomy( substr( $n, 6 ) );
			return $tax ? strtolower( $tax->labels->name ) : substr( $n, 6 );
		}
		if ( 0 === strpos( $n, 'meta:' ) ) {
			return self::field_name( substr( $n, 5 ) );
		}
		return '';
	}

	/** A custom field's name in words where it's a well-known one, otherwise the field's own name. */
	private static function field_name( $key ) {
		$known = array(
			'_thumbnail_id'            => __( 'featured image', 'livepull' ),
			'_wp_page_template'        => __( 'page template', 'livepull' ),
			'_wp_attachment_image_alt' => __( 'alt text', 'livepull' ),
			'_wp_attached_file'        => __( 'file', 'livepull' ),
			'_wp_attachment_metadata'  => __( 'image sizes', 'livepull' ),
			'_elementor_data'          => __( 'Elementor layout', 'livepull' ),
			'_elementor_page_settings' => __( 'Elementor page settings', 'livepull' ),
			'_fl_builder_data'         => __( 'Beaver Builder layout', 'livepull' ),
			'_fl_builder_draft'        => __( 'Beaver Builder draft', 'livepull' ),
			'_et_pb_use_builder'       => __( 'Divi on/off', 'livepull' ),
			'_et_pb_page_layout'       => __( 'Divi page layout', 'livepull' ),
			'panels_data'              => __( 'SiteOrigin layout', 'livepull' ),
			'_price'                   => __( 'price', 'livepull' ),
			'_regular_price'           => __( 'price', 'livepull' ),
			'_sale_price'              => __( 'sale price', 'livepull' ),
			'_stock'                   => __( 'stock', 'livepull' ),
			'_stock_status'            => __( 'stock status', 'livepull' ),
			'_sku'                     => __( 'SKU', 'livepull' ),
			'_product_image_gallery'   => __( 'product gallery', 'livepull' ),
		);
		if ( isset( $known[ $key ] ) ) {
			return $known[ $key ];
		}
		if ( in_array( $key, array( '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_trash_meta_comments_status', '_wp_desired_post_slug', '_wp_old_slug', '_wp_old_date' ), true ) ) {
			return ''; // WordPress's own records of an old address or a trip to the Bin.
		}
		if ( preg_match( '/^(_yoast_wpseo_title|rank_math_title|_aioseo_title|_seopress_titles_title)$/', $key ) ) {
			return __( 'SEO title', 'livepull' );
		}
		if ( preg_match( '/^(_yoast_wpseo_metadesc|rank_math_description|_aioseo_description|_seopress_titles_desc)$/', $key ) ) {
			return __( 'SEO description', 'livepull' );
		}
		if ( preg_match( '/^(_yoast_wpseo_|rank_math_|_aioseo_|_seopress_)/', $key ) ) {
			return __( 'SEO settings', 'livepull' );
		}
		if ( 0 === strpos( $key, '_menu_item_' ) ) {
			return __( 'menu link', 'livepull' );
		}
		if ( 0 === strpos( $key, '_et_pb_' ) ) {
			return __( 'Divi settings', 'livepull' );
		}
		if ( 0 === strpos( $key, '_elementor_' ) ) {
			return __( 'Elementor settings', 'livepull' );
		}
		/* translators: %s: custom field name */
		return sprintf( __( 'field "%s"', 'livepull' ), $key );
	}

	private static function revision_link( $post_id, $at ) {
		global $wpdb;
		if ( ! wp_revisions_enabled( get_post( $post_id ) ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return '';
		}
		$t   = strtotime( $at . ' UTC' );
		$rev = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE post_parent = %d AND post_type = 'revision' AND post_name NOT LIKE %s AND post_date_gmt BETWEEN %s AND %s
				 ORDER BY ABS( TIMESTAMPDIFF( SECOND, post_date_gmt, %s ) ), ID DESC LIMIT 1",
				$wpdb->posts,
				$post_id,
				'%' . $wpdb->esc_like( '-autosave-v1' ),
				gmdate( 'Y-m-d H:i:s', $t - 2 * MINUTE_IN_SECONDS ),
				gmdate( 'Y-m-d H:i:s', $t + 2 * MINUTE_IN_SECONDS ),
				$at
			)
		);
		return $rev ? admin_url( 'revision.php?revision=' . $rev ) : '';
	}

	/**
	 * On live: the box shown when an administrator opens the approval link from the Plugins tab
	 * on the other site. The request ID in the link is checked; nothing happens without a click.
	 */
	private static function approval_box() {
		$id = isset( $_GET['livepull_approve'] ) ? sanitize_text_field( wp_unslash( $_GET['livepull_approve'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides whether to show the box; the buttons post with a nonce.
		if ( '' === $id ) {
			return;
		}
		$q = LivePull_Full::pending_request( $id );
		if ( ! $q || 'waiting' !== $q['state'] || (int) $q['expires'] <= time() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'That request has expired or was already answered. Start again on the other site if you still want it.', 'livepull' ) . '</p></div>';
			return;
		}
		?>
		<div class="notice notice-warning livepull-approve">
			<p><strong><?php esc_html_e( 'A connected site wants plugin files from this site', 'livepull' ); ?></strong></p>
			<p><?php
			echo esc_html(
				sprintf(
					/* translators: 1: the asking site's address (as it describes itself), 2: its IP address */
					__( 'Request from %1$s (as it describes itself), IP address %2$s. For the next hour it could download the code of any plugin installed here (not the database, uploads, or data files such as logs, backups and keys), to make its plugins match this site. Approve only if you just asked for this there yourself.', 'livepull' ),
					$q['site'] ? $q['site'] : __( 'an unknown site', 'livepull' ),
					$q['ip'] ? $q['ip'] : __( 'unknown', 'livepull' )
				)
			);
			?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'livepull_save' ); ?>
				<input type="hidden" name="action" value="livepull_save"><input type="hidden" name="do" value="copy_decide">
				<input type="hidden" name="request" value="<?php echo esc_attr( $id ); ?>">
				<p><button class="button button-primary" name="decision" value="approve"><?php esc_html_e( 'Approve sending plugin files', 'livepull' ); ?></button>
				<button class="button" name="decision" value="decline"><?php esc_html_e( 'Decline', 'livepull' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/* ================================================================ AJAX */

	/** Every AJAX handler calls check_ajax_referer() first, then this capability check. */
	private static function guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'livepull' ) ), 403 );
		}
	}

	public static function ajax_status() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$notices = array();
		$remote  = LivePull_Puller::connect( $notices );
		if ( is_wp_error( $remote ) ) {
			wp_send_json_error( array( 'message' => $remote->get_error_message(), 'code' => $remote->get_error_code() ) );
		}
		$cursor = (int) get_option( 'livepull_cursor', 0 );
		$last   = get_option( 'livepull_last_pull' );
		$note   = LivePull_Puller::first_pull_note( $remote );
		wp_send_json_success( array(
			'live'       => $remote['home'],
			'host'       => preg_replace( '#^https?://#', '', LivePull_Config::remote() ),
			'never'      => ! $last,
			'held'       => count( LivePull_Puller::held() ),
			// Live's own count when it gives one (1.4.0+); older live sites: the raw gap.
			'waiting'    => isset( $remote['waiting'] ) && null !== $remote['waiting'] ? (int) $remote['waiting'] : max( 0, (int) $remote['last_id'] - $cursor ),
			/* translators: %s: time span, e.g. "5 mins" */
			'last_pull'  => $last ? sprintf( __( '%s ago', 'livepull' ), human_time_diff( strtotime( $last . ' UTC' ) ) ) : '',
			'local'      => count( LivePull_Importer::locally_changed() ),
			'conflicts'  => count( LivePull_Puller::conflicts() ),
			'notices'    => array_values( array_diff( $notices, array( $note ) ) ), // Shown by the Pull button instead.
			'first_note' => in_array( $note, $notices, true ) ? $note : '',
			'never_pulled'    => ! get_option( 'livepull_last_pull' ) || ! get_option( 'livepull_full_synced' ),
			'last_summary'    => get_option( 'livepull_last_summary', null ),
		) );
	}

	public static function ajax_pull() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$user = get_current_user_id();
		$tkey = 'livepull_run_' . $user;
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';

		if ( 'start' === $step ) {
			delete_transient( $tkey );
			$state = LivePull_Puller::start( array(
				'dry_run'      => ! empty( $_POST['dry'] ),
				'theirs'       => ! empty( $_POST['theirs'] ),
				'redownload'   => ! empty( $_POST['redownload'] ),
				'since'        => ! empty( $_POST['all'] ) ? '1970-01-01' : ( isset( $_POST['since'] ) ? sanitize_text_field( wp_unslash( $_POST['since'] ) ) : '' ),
				'exclude'      => self::posted_keys( 'exclude' ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- LivePull's own pull option (unticked items), not a get_posts() query.
				'include_held' => self::posted_keys( 'include_held' ),
			) );
			if ( is_wp_error( $state ) ) {
				wp_send_json_error( array( 'message' => $state->get_error_message(), 'code' => $state->get_error_code() ) );
			}
		} else {
			$state = get_transient( $tkey );
			if ( ! $state ) {
				wp_send_json_error( array( 'message' => __( 'This pull session expired. Start it again; progress so far is saved.', 'livepull' ) ) );
			}
		}

		$state = LivePull_Puller::step( $state );
		if ( is_wp_error( $state ) ) {
			delete_transient( $tkey );
			wp_send_json_error( array( 'message' => $state->get_error_message() ) );
		}

		if ( $state['done'] ) {
			delete_transient( $tkey );
		} else {
			set_transient( $tkey, $state, HOUR_IN_SECONDS );
		}

		$r = $state['report'];
		wp_send_json_success( array(
			'done'      => $state['done'],
			'dry'       => (bool) $state['opts']['dry_run'],
			'page'      => $state['page'],
			'after'     => $state['after'],
			'last_id'   => (int) $state['remote']['last_id'],
			'mode'      => $state['mode'],
			'notices'   => 1 === $state['page'] ? $state['notices'] : array(),
			'backup'    => $state['backup_file'] ? basename( $state['backup_file'] ) : '',
			'report'    => array(
				'created'   => $r['created'],
				'updated'   => $r['updated'],
				'deleted'   => $r['deleted'],
				'conflicts' => array_values( $r['conflicts'] ),
				'skipped'   => $r['skipped'],
				'errors'    => $r['errors'],
				'held'      => isset( $r['held'] ) ? $r['held'] : array(),
				'files'     => $r['files'],
			),
			'preview'   => $state['done'] && $state['opts']['dry_run'] ? array_values( $state['preview'] ) : array(),
			'held_count' => count( LivePull_Puller::held() ),
			'activity'  => $state['activity'],
			'dl_total'  => (int) $state['dl_total'],
			'dl_done'   => (int) $state['dl_done'],
			'conflicts_html' => $state['done'] ? self::capture( array( __CLASS__, 'conflicts_table' ), LivePull_Puller::conflicts() ) : '',
			'conflict_count' => count( LivePull_Puller::conflicts() ),
			'history_html'   => $state['done'] && ! $state['opts']['dry_run'] ? self::capture( array( __CLASS__, 'history_table' ), LivePull_History::all() ) : '',
		) );
	}

	/** Item keys ("post:abc123…") posted as a JSON list. */
	private static function posted_keys( $field ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- called from ajax_pull() after check_ajax_referer().
		$raw  = isset( $_POST[ $field ] ) ? json_decode( sanitize_textarea_field( wp_unslash( $_POST[ $field ] ) ), true ) : array();
		$keys = array();
		foreach ( (array) $raw as $k ) {
			if ( is_string( $k ) && preg_match( '/^(post|term|option|comment):[a-f0-9]{32}$/', $k ) ) {
				$keys[] = $k;
			}
		}
		return $keys;
	}

	/** Side-by-side view of one conflict. */
	public static function ajax_compare() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$key  = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		$who  = '';
		$rows = LivePull_Puller::compare( $key, $who );
		if ( is_wp_error( $rows ) ) {
			wp_send_json_error( array( 'message' => $rows->get_error_message() ) );
		}
		$html  = '<div class="livepull-compare">' . ( $who ? '<p class="livepull-who"><strong>' . esc_html( $who ) . '</strong></p>' : '' );
		$same  = array();
		foreach ( $rows as $r ) {
			if ( $r['live'] === $r['local'] ) {
				$same[] = $r['label'];
				continue;
			}
			$diff  = wp_text_diff( $r['local'], $r['live'], array( 'title_left' => __( 'This site', 'livepull' ), 'title_right' => __( 'Live', 'livepull' ), 'show_split_view' => true ) );
			$html .= '<h4>' . esc_html( $r['label'] ) . '</h4>' . ( $diff ? $diff : '<p class="livepull-compare-same">' . esc_html__( 'Only spacing differs.', 'livepull' ) . '</p>' );
		}
		if ( $same ) {
			/* translators: %s: list of field names */
			$html .= '<p class="livepull-compare-same">' . esc_html( sprintf( __( 'The same in both: %s.', 'livepull' ), implode( ', ', $same ) ) ) . '</p>';
		}
		$html .= '</div>';
		wp_send_json_success( array( 'html' => wp_kses_post( $html ) ) );
	}

	/** Connection check: each step with what's wrong and how to fix it. */
	public static function ajax_health() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$checks = LivePull_Health::run();
		$fails  = count( array_filter( $checks, function ( $c ) {
			return 'fail' === $c['status'];
		} ) );
		wp_send_json_success( array( 'html' => self::checks_html( $checks ), 'fails' => $fails ) );
	}

	private static function checks_html( array $checks ) {
		$icons = array( 'ok' => '✓', 'warn' => '!', 'fail' => '✕' );
		$html  = '<ul class="livepull-checks">';
		foreach ( $checks as $c ) {
			$html .= '<li class="is-' . esc_attr( $c['status'] ) . '"><strong>' . esc_html( $icons[ $c['status'] ] . ' ' . $c['title'] ) . '</strong>';
			if ( $c['detail'] ) {
				$html .= ' <span class="description">' . esc_html( $c['detail'] ) . '</span>';
			}
			if ( $c['fix'] ) {
				$html .= '<p class="livepull-fix"><strong>' . esc_html__( 'How to fix:', 'livepull' ) . '</strong> ' . esc_html( $c['fix'] ) . '</p>';
			}
			$html .= '</li>';
		}
		return $html . '</ul>';
	}

	/** "Report a problem": the details to paste, and a pre-filled GitHub issue link. */
	public static function ajax_diagnostics() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$text = LivePull_Health::diagnostics();
		wp_send_json_success( array( 'text' => $text, 'issue_url' => LivePull_Health::issue_url( $text ) ) );
	}

	public static function save_schedule() {
		check_admin_referer( 'livepull_schedule' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'livepull' ) );
		}
		LivePull_Schedule::save(
			isset( $_POST['every'] ) ? sanitize_key( wp_unslash( $_POST['every'] ) ) : 'off',
			! empty( $_POST['email'] )
		);
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'msg' => 'schedule' ) ) );
		exit;
	}

	/** Remove items from the held-back list without pulling them. */
	public static function ajax_forget_held() {
		check_ajax_referer( 'livepull' );
		self::guard();
		LivePull_Puller::forget_held( self::posted_keys( 'keys' ) );
		wp_send_json_success( array( 'held_count' => count( LivePull_Puller::held() ) ) );
	}

	public static function ajax_cancel() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$mine = get_transient( 'livepull_run_' . get_current_user_id() );
		$res  = LivePull_Puller::cancel( is_array( $mine ) && ! empty( $mine['lock'] ) ? $mine['lock'] : '' );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message(), 'code' => $res->get_error_code() ) );
		}
		delete_transient( 'livepull_run_' . get_current_user_id() );
		wp_send_json_success( array( 'message' => __( 'Stopped. Everything up to the last finished batch is kept; pull again to continue.', 'livepull' ) ) );
	}

	/** Plugins tab: what differs from live. */
	public static function ajax_plugins_compare() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$rows = LivePull_Plugins::compare();
		if ( is_wp_error( $rows ) ) {
			wp_send_json_error( array( 'message' => $rows->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'html'       => self::capture( array( __CLASS__, 'plugins_table' ), $rows ),
				'have_grant' => '' !== (string) get_transient( 'livepull_plugin_grant_' . get_current_user_id() ),
			)
		);
	}

	/** Plugins tab: bring one plugin in line with live (switching on comes after, see below). */
	public static function ajax_plugins_update() {
		check_ajax_referer( 'livepull' );
		self::guard();
		if ( ! current_user_can( 'install_plugins' ) || ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( array( 'message' => __( 'Your account can\'t install plugins on this site.', 'livepull' ) ) );
		}
		$file = isset( $_POST['plugin'] ) ? sanitize_text_field( wp_unslash( $_POST['plugin'] ) ) : '';
		if ( ! LivePull_Plugins::valid_file( $file ) ) {
			wp_send_json_error( array( 'message' => __( 'That plugin isn\'t in the list any more. Click Check plugins and try again.', 'livepull' ) ) );
		}
		$res = LivePull_Plugins::update( $file, (string) get_transient( 'livepull_plugin_grant_' . get_current_user_id() ), false );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error(
				array(
					'message'        => $res->get_error_message(),
					'needs_approval' => in_array( $res->get_error_code(), array( 'livepull_plugin_needs_approval', 'livepull_plugin_grant' ), true ),
				)
			);
		}
		wp_send_json_success( $res );
	}

	/** Plugins tab: switch on the updated plugins that are on at live, in an order that works. */
	public static function ajax_plugins_activate() {
		check_ajax_referer( 'livepull' );
		self::guard();
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( array( 'message' => __( 'Your account can\'t switch plugins on here.', 'livepull' ) ) );
		}
		$raw   = isset( $_POST['plugins'] ) ? sanitize_text_field( wp_unslash( $_POST['plugins'] ) ) : '';
		$files = array_filter( explode( ',', $raw ) );
		$out   = array();
		foreach ( LivePull_Plugins::activate( $files ) as $f => $r ) {
			if ( true !== $r ) {
				$out[] = $f . ': ' . $r;
			}
		}
		wp_send_json_success( array( 'failed' => $out ) );
	}

	/**
	 * Plugins tab table.
	 *
	 * @param array $rows From LivePull_Plugins::compare().
	 */
	public static function plugins_table( array $rows ) {
		if ( ! $rows ) {
			echo '<p class="livepull-empty">' . esc_html__( 'Every plugin live has is here at the same version.', 'livepull' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped livepull-plugins-table">
			<thead><tr>
				<td class="check-column"><input type="checkbox" class="livepull-plugins-all" aria-label="<?php esc_attr_e( 'Tick all', 'livepull' ); ?>"></td>
				<th><?php esc_html_e( 'Plugin', 'livepull' ); ?></th><th><?php esc_html_e( 'This site', 'livepull' ); ?></th><th><?php esc_html_e( 'Live', 'livepull' ); ?></th><th><?php esc_html_e( 'Downloads from', 'livepull' ); ?></th>
			</tr></thead>
			<tbody>
			<?php
			foreach ( $rows as $r ) :
				// Ticked by default only for an ordinary update; new plugins, plugins off on live and
				// downgrades are left for you to tick.
				// Must-use plugins run on every request and can't be paused if they fail, so they're only ever installed when you tick them.
				$ticked = '' === $r['blocked'] && 'differs' === $r['state'] && $r['live_active'] && ! $r['newer_here'] && empty( $r['mu'] );
				?>
				<tr data-plugin="<?php echo esc_attr( $r['file'] ); ?>" data-source="<?php echo esc_attr( $r['source'] ); ?>">
					<th class="check-column"><input type="checkbox" class="livepull-plugin-pick" <?php checked( $ticked ); ?> <?php disabled( '' !== $r['blocked'] ); ?> aria-label="<?php echo esc_attr( $r['name'] ); ?>"></th>
					<td><strong><?php echo esc_html( $r['name'] ); ?></strong><?php echo ! empty( $r['mu'] ) ? ' <span class="livepull-pill">' . esc_html__( 'must-use', 'livepull' ) . '</span>' : ''; ?>
						<?php if ( '' !== $r['blocked'] ) : ?>
							<br><span class="description"><?php echo esc_html( $r['blocked'] ); ?></span>
						<?php elseif ( $r['newer_here'] ) : ?>
							<br><span class="description"><?php esc_html_e( 'Newer on this site: live\'s version would be a downgrade.', 'livepull' ); ?></span>
						<?php elseif ( ! $r['live_active'] ) : ?>
							<br><span class="description"><?php echo esc_html( 'missing' === $r['state'] ? __( 'Switched off on live, so it\'s installed but left off here.', 'livepull' ) : __( 'Switched off on live (LivePull doesn\'t switch it off here).', 'livepull' ) ); ?></span>
						<?php endif; ?>
					</td>
					<td><?php echo '' !== $r['here'] ? esc_html( $r['here'] ) : esc_html__( 'not installed', 'livepull' ); ?></td>
					<td><?php echo esc_html( $r['live'] ); ?></td>
					<td><?php echo 'org' === $r['source'] ? esc_html__( 'WordPress.org', 'livepull' ) : esc_html__( 'Live (you approve it on live)', 'livepull' ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p><button type="button" class="button button-primary" id="livepull-plugins-go"><?php esc_html_e( 'Match ticked plugins to live', 'livepull' ); ?></button></p>
		<?php
	}

	/** Plugins tab: ask live to approve sending plugin files, and get the link to approve it there. */
	public static function ajax_full_request() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$res = LivePull_Puller::client()->get( 'full-request', array( 'site' => home_url(), 'purpose' => 'plugins' ) );
		if ( is_wp_error( $res ) ) {
			$msg = $res->get_error_message();
			$data = $res->get_error_data();
			if ( ( is_array( $data ) && isset( $data['status'] ) && 404 === (int) $data['status'] ) || 'rest_no_route' === $res->get_error_code() ) {
				$msg = __( 'Live has a LivePull older than 1.6.0, which can\'t send plugin files. Update LivePull on live first.', 'livepull' );
			}
			wp_send_json_error( array( 'message' => $msg ) );
		}
		if ( empty( $res['id'] ) || empty( $res['approve_url'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Live didn\'t answer as expected. Check live runs LivePull 1.6.0 or later, then try again.', 'livepull' ) ) );
		}
		set_transient( 'livepull_plugin_req_' . get_current_user_id(), array( 'id' => (string) $res['id'] ), 20 * MINUTE_IN_SECONDS );
		$url   = esc_url_raw( (string) $res['approve_url'] );
		$strip = function ( $u ) {
			$h = strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) );
			return 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : $h;
		};
		if ( ! $url || ! in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) || '' === $strip( $url ) || $strip( $url ) !== $strip( LivePull_Config::remote() ) ) {
			wp_send_json_error( array( 'message' => __( 'The live site sent an approval link for a different address, so LivePull didn\'t open it.', 'livepull' ) ) );
		}
		wp_send_json_success( array( 'approve_url' => $url ) );
	}

	/** Plugins tab: has live approved sending plugin files yet? Once it has, keep the grant for the hour. */
	public static function ajax_full_request_status() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$key = 'livepull_plugin_req_' . get_current_user_id();
		$req = get_transient( $key );
		$id  = is_array( $req ) && isset( $req['id'] ) ? (string) $req['id'] : '';
		if ( '' === $id ) {
			wp_send_json_success( array( 'state' => 'gone' ) );
		}
		$res = LivePull_Puller::client()->get( 'full-request-status', array( 'id' => $id ) );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$state = isset( $res['state'] ) ? sanitize_key( $res['state'] ) : 'gone';
		if ( 'approved' === $state && ! empty( $res['grant'] ) ) {
			// Plugin files only, for the next hour; kept for this user's updates.
			set_transient( 'livepull_plugin_grant_' . get_current_user_id(), preg_replace( '/\s+/', '', (string) $res['grant'] ), HOUR_IN_SECONDS - 60 );
		}
		if ( 'waiting' !== $state ) {
			delete_transient( $key );
		}
		wp_send_json_success( array( 'state' => $state ) );
	}

	public static function ajax_full() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$tkey = 'livepull_full_' . get_current_user_id();
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
		if ( 'cancel' === $step ) {
			delete_transient( $tkey );
			LivePull_Full::request_cancel(); // The running step stops itself and cleans up.
			wp_send_json_success( array( 'message' => __( 'Cancelled. Nothing on this site was changed.', 'livepull' ) ) );
		}
		if ( 'start' === $step ) {
			delete_transient( $tkey );
			// The grant code pasted from live (kept until the copy uses it).
			$pasted = isset( $_POST['grant'] ) ? preg_replace( '/\s+/', '', sanitize_text_field( wp_unslash( $_POST['grant'] ) ) ) : '';
			if ( '' !== $pasted ) {
				update_option( 'livepull_full_copy_grant', $pasted, false );
			}
			$state = LivePull_Full::start( array( 'files' => ! empty( $_POST['files'] ), 'keep_local' => ! empty( $_POST['keep'] ) ) );
		} else {
			$state = get_transient( $tkey );
			if ( ! $state ) {
				wp_send_json_error( array( 'message' => __( 'This copy session expired. Start again (nothing was changed).', 'livepull' ) ) );
			}
		}
		if ( is_wp_error( $state ) ) {
			wp_send_json_error( array( 'message' => $state->get_error_message(), 'code' => $state->get_error_code() ) );
		}
		$login = wp_login_url( self::url() );
		$state = LivePull_Full::step( $state );
		if ( is_wp_error( $state ) ) {
			delete_transient( $tkey );
			wp_send_json_error( array( 'message' => $state->get_error_message(), 'code' => $state->get_error_code() ) );
		}
		if ( ! $state['done'] ) {
			set_transient( $tkey, $state, HOUR_IN_SECONDS );
		}
		$pct = 0;
		if ( 'tables' === $state['phase'] && $state['rows_total'] ) {
			$pct = 5 + 70 * min( 1, $state['rows_done'] / $state['rows_total'] );
		} elseif ( 'files' === $state['phase'] ) {
			$pct = 75 + 23 * ( $state['files_total'] ? min( 1, $state['files_done'] / $state['files_total'] ) : 0 );
		} elseif ( $state['done'] ) {
			$pct = 100;
		}
		wp_send_json_success( array(
			'done'      => $state['done'],
			'activity'  => $state['activity'],
			'pct'       => round( $pct ),
			'tables'    => count( $state['tables'] ),
			'rows'      => $state['rows_done'],
			'files_got' => $state['files_got'],
			'errors'    => array_slice( $state['errors'], 0, 20 ),
			'backup'    => $state['backup_file'] ? basename( $state['backup_file'] ) : '',
			'kept'      => isset( $state['kept_back'] ) ? (int) $state['kept_back'] : 0,
			'kept_conflicts' => isset( $state['kept_conflicts'] ) ? (int) $state['kept_conflicts'] : 0,
			'notices'   => ! empty( $state['notices'] ) && 'start' === $step ? $state['notices'] : array(),
			'login'     => $login,
		) );
	}

	public static function ajax_restore() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$file = LivePull_Backup::find( isset( $_POST['file'] ) ? sanitize_file_name( wp_unslash( $_POST['file'] ) ) : '' );
		if ( ! $file ) {
			wp_send_json_error( array( 'message' => __( 'Backup not found.', 'livepull' ) ) );
		}
		$lock = LivePull_Puller::lock_acquire( 'restore' );
		if ( '' === $lock ) {
			wp_send_json_error( array( 'message' => __( 'A pull or copy is running. Wait for it to finish, or stop it first.', 'livepull' ) ) );
		}
		// Safety net: back up the current state first, so a restore can itself be undone.
		$now = LivePull_Backup::create( 0 === strpos( basename( $file ), 'pre-copy-' ), $file );
		if ( is_wp_error( $now ) ) {
			LivePull_Puller::lock_release( $lock );
			wp_send_json_error( array( 'message' => sprintf( /* translators: %s: error message */ __( 'Could not back up the current state first: %s', 'livepull' ), $now->get_error_message() ) ) );
		}
		$res = LivePull_Backup::restore( $file ); // Clears the lock when it finishes.
		if ( is_wp_error( $res ) ) {
			LivePull_Puller::lock_release( $lock );
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( array(
			'message'  => __( 'Restored. This site is back to how it was before that pull.', 'livepull' ),
			'redirect' => self::url( array( 'restored' => 1 ) ),
		) );
	}

	public static function ajax_resolve() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$key  = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		$keys = array_filter( array_map( 'trim', explode( ',', $key ) ) ); // A menu row covers the menu and its links.
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		if ( 'keep' === $mode ) {
			foreach ( $keys as $k ) {
				LivePull_Puller::keep( $k );
			}
			$message = __( 'Kept your version.', 'livepull' );
		} else {
			$r = LivePull_Puller::take_many( $keys );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( array( 'message' => $r->get_error_message() ) );
			}
			$message = $r['errors'] ? __( 'Updated with warnings: ', 'livepull' ) . implode( '; ', $r['errors'] ) : __( 'Replaced with the live version.', 'livepull' );
		}
		wp_send_json_success( array( 'message' => $message, 'conflict_count' => count( LivePull_Puller::conflicts() ) ) );
	}

	public static function ajax_local_changes() {
		check_ajax_referer( 'livepull' );
		self::guard();
		$rows = LivePull_Puller::local_changes();
		if ( ! $rows ) {
			$html = '<p class="livepull-empty">' . esc_html__( 'Nothing changed here since the last pull.', 'livepull' ) . '</p>';
		} else {
			$html = '<table class="widefat striped livepull-table"><thead><tr><th>' . esc_html__( 'Item', 'livepull' ) . '</th><th>' . esc_html__( 'Change', 'livepull' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				$html .= sprintf(
					'<tr><td>%s</td><td>%s</td></tr>',
					$row['edit'] ? '<a href="' . esc_url( $row['edit'] ) . '">' . esc_html( $row['item'] ) . '</a>' : esc_html( $row['item'] ),
					esc_html( $row['action'] )
				);
			}
			$html .= '</tbody></table>';
		}
		wp_send_json_success( array( 'html' => $html, 'count' => count( $rows ) ) );
	}

	/** HTML from one of the screen's own render functions (for AJAX replies). */
	private static function capture( $cb, $arg ) {
		ob_start();
		try {
			call_user_func( $cb, $arg );
		} finally {
			$html = (string) ob_get_clean(); // Always closed, even if rendering fails.
		}
		return $html;
	}
}
