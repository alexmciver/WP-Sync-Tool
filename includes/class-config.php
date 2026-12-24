<?php
defined( 'ABSPATH' ) || exit;

// Direct queries on purpose, and nothing here should be cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Settings, exclusions and install routine.
 *
 * wp-config.php constants:
 *   LIVEPULL_SECRET              (both sites) shared key, 32+ characters.
 *   LIVEPULL_REMOTE              (local only) live site URL, e.g. https://example.co.uk
 *   LIVEPULL_REMOTE_BASIC_AUTH   (optional)   "user:pass" if live/staging is behind basic auth.
 *   LIVEPULL_EXCLUDE_POST_TYPES  (optional)   comma list of extra post types to never sync.
 *   LIVEPULL_EXCLUDE_TAXONOMIES  (optional)   comma list of extra taxonomies to never sync.
 *   LIVEPULL_DEFAULT_AUTHOR      (optional)   local user login for posts whose author doesn't exist locally.
 */
final class LivePull_Config {

	const VERSION  = '1.6.2';
	const META_KEY = '_livepull_id';
	/** On a post a pull left in the Bin because live deleted it (emptying the Bin isn't a change here). */
	const GONE_KEY = '_livepull_gone_on_live';

	/** "live", "local" (a local or staging copy) or "" (not chosen yet). A site connected to live is always local. */
	public static function role() {
		if ( self::remote() ) {
			return 'local';
		}
		$r = get_option( 'livepull_role', '' );
		return in_array( $r, array( 'live', 'local' ), true ) ? $r : '';
	}

	/** Constants in wp-config.php win; otherwise the values saved on LivePull. */
	public static function secret() {
		return defined( 'LIVEPULL_SECRET' ) ? (string) LIVEPULL_SECRET : (string) get_option( 'livepull_secret', '' );
	}

	public static function remote() {
		$url = defined( 'LIVEPULL_REMOTE' ) ? (string) LIVEPULL_REMOTE : (string) get_option( 'livepull_remote', '' );
		return untrailingslashit( trim( $url ) );
	}

	/** A key saved on the settings screen beats an old LIVEPULL_SECRET in wp-config.php. */
	public static function remote_secret() {
		return self::remote_secret_source()[0];
	}

	/** @return array{0:string,1:string} [ key, where it came from ] */
	public static function remote_secret_source() {
		if ( defined( 'LIVEPULL_REMOTE_SECRET' ) ) {
			return array( (string) LIVEPULL_REMOTE_SECRET, 'LIVEPULL_REMOTE_SECRET in wp-config.php' );
		}
		$pasted = trim( (string) get_option( 'livepull_remote_secret', '' ) );
		if ( '' !== $pasted ) {
			return array( $pasted, 'the key pasted on the LivePull screen' );
		}
		if ( defined( 'LIVEPULL_SECRET' ) ) {
			return array( (string) LIVEPULL_SECRET, 'LIVEPULL_SECRET in wp-config.php' );
		}
		return array( (string) get_option( 'livepull_secret', '' ), "this site's own key" );
	}

	/** "…a1b2" so keys can be compared on screen without showing them. */
	public static function key_hint( $key ) {
		$key = (string) $key;
		return strlen( $key ) >= 8 ? '…' . substr( $key, -4 ) : '(none)';
	}

	/**
	 * Our folder in uploads: livepull-<random>/<sub>. The random part is per site so it
	 * can't be guessed, and there are deny rules too.
	 */
	public static function work_dir( $sub = '' ) {
		$suffix = get_option( 'livepull_backup_suffix' );
		if ( ! $suffix || ! preg_match( '/^[a-z0-9]{24}$/', $suffix ) ) {
			$suffix = strtolower( wp_generate_password( 24, false ) );
			update_option( 'livepull_backup_suffix', $suffix, false );
		}
		$uploads = wp_get_upload_dir();
		$dir     = wp_normalize_path( untrailingslashit( $uploads['basedir'] ) ) . '/livepull-' . $suffix;
		$dirs    = array( $dir );
		if ( '' !== (string) $sub ) {
			$dir   .= '/' . $sub;
			$dirs[] = $dir;
		}
		foreach ( $dirs as $d ) {
			if ( ! is_dir( $d ) ) {
				wp_mkdir_p( $d );
			}
			LivePull_Backup::protect( $d );
		}
		return $dir;
	}

	/** Server folders that settings sometimes store (swapped for this site's in a full copy). */
	public static function paths() {
		$uploads = wp_get_upload_dir();
		return array(
			'uploads' => wp_normalize_path( untrailingslashit( $uploads['basedir'] ) ),
			'content' => wp_normalize_path( dirname( get_theme_root() ) ),
		);
	}

	/** Is this uploads-relative path inside LivePull's own work folder? */
	public static function is_work_path( $rel ) {
		return (bool) preg_match( '#^livepull-[a-z0-9]{24}(/|$)#', ltrim( wp_normalize_path( (string) $rel ), '/' ) );
	}

	/**
	 * Strip query strings (signed S3 links have credentials in them) and key endings from a
	 * message before it's stored or shown.
	 */
	public static function scrub( $text ) {
		$text = preg_replace( '#\b(https?://[^\s?"\'<>]+)\?[^\s"\'<>]*#i', '$1?…', (string) $text );
		// Key hints always look like "…a1b2" (see key_hint()), so only that shape is hidden.
		return preg_replace( '/…[A-Za-z0-9]{4}(?![A-Za-z0-9])/u', '…****', $text );
	}

	public static function page_size() {
		return defined( 'LIVEPULL_PAGE_SIZE' ) ? max( 1, min( 200, (int) LIVEPULL_PAGE_SIZE ) ) : 50;
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'livepull_log';
	}

	/** Optional content types. Live records them all, each local site picks what it wants. */
	public static function optional_groups() {
		return array(
			'templates'   => array(
				'label'      => __( 'Page-builder templates: Elementor templates, Divi Library and Theme Builder, Beaver Builder and Bricks templates', 'livepull' ),
				'post_types' => array(
					'et_pb_layout', 'et_template', 'et_header_layout', 'et_body_layout', 'et_footer_layout',
					'et_theme_builder', 'elementor_library', 'fl-builder-template', 'bricks_template',
				),
				'taxonomies' => array(
					'layout_category', 'layout_type', 'scope', 'module_width', 'layout_pack', 'layout_tag',
					'elementor_library_type', 'elementor_library_category',
				),
				'default'    => false,
			),
			'forms'       => array(
				'label'      => __( 'Forms: Contact Form 7 and WPForms forms, never entries. Their settings come too, including who they email, so test messages from this site go to those addresses.', 'livepull' ),
				'post_types' => array( 'wpcf7_contact_form', 'wpforms' ),
				'default'    => false,
			),
			'comments'    => array(
				'label'   => __( 'Comments and product reviews: approved and awaiting approval, never spam. Commenters\' names and email addresses come too; their IP addresses never do.', 'livepull' ),
				'default' => false,
			),
			'acf_options' => array(
				'label'   => __( 'ACF options pages: site-wide fields your client edits. These sometimes hold API keys or tracking scripts, which would then run on this site too.', 'livepull' ),
				'options' => array( 'options_*', '_options_*' ),
				'default' => false,
			),
		);
	}

	/** Which optional groups this site accepts: group => bool. */
	public static function groups() {
		$saved = get_option( 'livepull_groups', array() );
		$out   = array();
		foreach ( self::optional_groups() as $g => $def ) {
			$out[ $g ] = isset( $saved[ $g ] ) ? (bool) $saved[ $g ] : $def['default'];
		}
		return $out;
	}

	public static function group_on( $group ) {
		$g = self::groups();
		return ! empty( $g[ $group ] );
	}

	public static function save_groups( array $on ) {
		$out = array();
		foreach ( array_keys( self::optional_groups() ) as $g ) {
			$out[ $g ] = ! empty( $on[ $g ] );
		}
		update_option( 'livepull_groups', $out, false );
	}

	/** The optional group a post type, taxonomy or option name belongs to, or ''. */
	public static function group_of( $kind, $name ) {
		foreach ( self::optional_groups() as $g => $def ) {
			if ( 'option' === $kind ) {
				foreach ( isset( $def['options'] ) ? $def['options'] : array() as $pattern ) {
					if ( fnmatch( $pattern, (string) $name ) ) {
						return $g;
					}
				}
			} elseif ( in_array( $name, isset( $def[ $kind ] ) ? $def[ $kind ] : array(), true ) ) {
				return $g;
			}
		}
		return '';
	}

	/** Comment meta with IP addresses, browsers or spam checks. Never synced. */
	public static function is_private_comment_meta( $key ) {
		return (bool) preg_match( '/akismet|antispam|spam|(^|_)ip($|_)|ip_address|user_?agent|remote_addr/i', (string) $key );
	}

	/** False if this belongs to an optional group that's switched off here. */
	public static function wanted( array $item ) {
		$type = isset( $item['type'] ) ? $item['type'] : '';
		if ( 'comment' === $type ) {
			return self::group_on( 'comments' );
		}
		if ( ! empty( $item['deleted'] ) ) {
			return true;
		}
		if ( 'post' === $type && isset( $item['post']['post_type'] ) ) {
			$g = self::group_of( 'post_types', $item['post']['post_type'] );
			if ( 'elementor_library' === $item['post']['post_type']
				&& isset( $item['meta']['_elementor_template_type'][0] )
				&& 'kit' === $item['meta']['_elementor_template_type'][0] ) {
				return false; // Elementor's site kit is your design system: never pulled.
			}
		} elseif ( 'term' === $type && isset( $item['term']['taxonomy'] ) ) {
			$g = self::group_of( 'taxonomies', $item['term']['taxonomy'] );
		} elseif ( 'option' === $type && isset( $item['option']['name'] ) ) {
			$g = self::group_of( 'option', $item['option']['name'] );
		} else {
			$g = '';
		}
		return '' === $g || self::group_on( $g );
	}

	/** Post types live records and sends (everything except internals; optional groups included). */
	public static function recordable_post_type( $type ) {
		return $type && ! in_array( $type, self::excluded_post_types( false ), true );
	}

	public static function recordable_taxonomy( $tax ) {
		return $tax && ! in_array( $tax, self::excluded_taxonomies( false ), true );
	}

	/**
	 * Post types that are never synced: site structure, and things like orders.
	 *
	 * @param bool $local true: what this site accepts (optional groups switched off here are
	 *                    excluded); false: what this site records and sends as a live site.
	 */
	public static function excluded_post_types( $local = true ) {
		$defaults = array(
			// Core internals and structure.
			'revision', 'customize_changeset', 'oembed_cache', 'user_request',
			'custom_css', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation',
			'wp_font_family', 'wp_font_face',
			// ACF definitions (keep these in acf-json + Git).
			'acf-field-group', 'acf-field', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page',
			// Elementor code snippets, custom fonts and icon sets.
			'elementor_snippet', 'elementor_font', 'elementor_icons',
			// WooCommerce orders and subscriptions (never copy customer orders).
			'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_subscription',
			// Background job queues.
			'scheduled-action',
		);
		if ( ! self::pull_menus() ) {
			$defaults[] = 'nav_menu_item';
		}
		if ( $local ) {
			foreach ( self::optional_groups() as $g => $def ) {
				if ( ! empty( $def['post_types'] ) && ! self::group_on( $g ) ) {
					$defaults = array_merge( $defaults, $def['post_types'] );
				}
			}
		}
		$extra = defined( 'LIVEPULL_EXCLUDE_POST_TYPES' ) ? array_map( 'trim', explode( ',', LIVEPULL_EXCLUDE_POST_TYPES ) ) : array();
		return array_values( array_unique( array_filter( apply_filters( 'livepull_excluded_post_types', array_merge( $defaults, $extra ) ) ) ) );
	}

	public static function excluded_taxonomies( $local = true ) {
		$defaults = array(
			'link_category', 'wp_theme', 'wp_template_part_area',
			// Action Scheduler.
			'action-group',
		);
		if ( ! self::pull_menus() ) {
			$defaults[] = 'nav_menu';
		}
		if ( $local ) {
			foreach ( self::optional_groups() as $g => $def ) {
				if ( ! empty( $def['taxonomies'] ) && ! self::group_on( $g ) ) {
					$defaults = array_merge( $defaults, $def['taxonomies'] );
				}
			}
		}
		$extra = defined( 'LIVEPULL_EXCLUDE_TAXONOMIES' ) ? array_map( 'trim', explode( ',', LIVEPULL_EXCLUDE_TAXONOMIES ) ) : array();
		return array_values( array_unique( array_filter( apply_filters( 'livepull_excluded_taxonomies', array_merge( $defaults, $extra ) ) ) ) );
	}

	/** Meta keys that are never copied (editor locks, our own ID, ping queues). */
	public static function ignored_meta_keys() {
		return apply_filters(
			'livepull_ignored_meta_keys',
			array( self::META_KEY, self::GONE_KEY, '_edit_lock', '_edit_last', '_encloseme', '_pingme' )
		);
	}

	/** Menus are pulled unless LIVEPULL_PULL_MENUS is false. */
	public static function pull_menus() {
		return ! defined( 'LIVEPULL_PULL_MENUS' ) || LIVEPULL_PULL_MENUS;
	}

	/**
	 * Options that get pulled: name or pattern => true, or a list of sub-keys.
	 *
	 * Just what clients change themselves. Add more with LIVEPULL_PULL_OPTIONS or the
	 * livepull_pulled_options filter.
	 */
	public static function pulled_options() {
		$o = array(
			'blogname'        => true,
			'blogdescription' => true,
			'show_on_front'   => true,
			'page_on_front'   => true,
			'page_for_posts'  => true,
			'sticky_posts'    => true,
			'site_icon'       => true,
			'theme_mods_*'    => array( 'nav_menu_locations', 'custom_logo' ), // Menu locations + logo only.
		);
		// ACF options pages (site-wide fields): values are options_{name}, field references _options_{name}.
		if ( function_exists( 'acf_get_field' ) ) {
			$o['options_*']  = true;
			$o['_options_*'] = true;
		}
		if ( ! self::pull_menus() ) {
			$o['theme_mods_*'] = array( 'custom_logo' );
		}
		if ( defined( 'LIVEPULL_PULL_OPTIONS' ) ) {
			foreach ( array_filter( array_map( 'trim', explode( ',', (string) LIVEPULL_PULL_OPTIONS ) ) ) as $n ) {
				$o[ $n ] = true;
			}
		}
		return apply_filters( 'livepull_pulled_options', $o );
	}

	/**
	 * Never pulled, whatever the filters say: site address, logins, active code, our own
	 * connection.
	 */
	public static function option_forbidden( $name ) {
		global $wpdb;
		$name = strtolower( (string) $name );
		$deny = array( 'siteurl', 'home', 'active_plugins', 'active_sitewide_plugins', 'recently_activated', 'users_can_register',
			'default_role', 'admin_email', 'new_admin_email', 'template', 'stylesheet', 'cron', 'upload_path', 'upload_url_path',
			'uninstall_plugins', 'auto_update_plugins', 'auto_update_themes', 'secret_key', 'nonce_key', 'nonce_salt', 'auth_key', 'auth_salt',
			'logged_in_key', 'logged_in_salt', 'secure_auth_key', 'secure_auth_salt', 'db_version', 'initial_db_version',
			strtolower( $wpdb->prefix . 'user_roles' ) );
		return in_array( $name, $deny, true )
			|| 0 === strpos( $name, 'livepull_' )
			|| 0 === strpos( $name, '_transient' )
			|| 0 === strpos( $name, '_site_transient' )
			|| self::option_secret( $name );
	}

	/**
	 * Does this option name look like a credential?
	 *
	 * "key", "api" and "auth" only count as whole words (api_key, openaiApiKey), so
	 * "author_bio" and "monkey" are fine.
	 */
	public static function option_secret( $name ) {
		$name = (string) $name;
		if ( preg_match(
			'/secret|token|passw|pwd|credential|salt|nonce|connector|apikey|authkey|privatekey|licen[cs]ekey/i',
			str_replace( array( '_', '-', ' ', '.' ), '', $name )
		) ) {
			return true;
		}
		// Words separated by anything that isn't a letter or digit, or by a capital (openaiApiKey).
		$words = strtolower( preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $name ) );
		return (bool) preg_match( '/(^|[^a-z0-9])(keys?|api|auth)([^a-z0-9]|$)/', $words );
	}

	/** May a pull write this setting? Only the configured pulled settings, never forbidden ones. */
	public static function option_allowed( $name ) {
		return ! self::option_forbidden( $name ) && null !== self::option_spec( $name );
	}

	/** @return true|array|null how an option is pulled (whole / sub-keys), or null if it isn't. */
	public static function option_spec( $name ) {
		if ( self::option_forbidden( $name ) ) {
			return null; // Credentials and site-critical settings have no spec, whatever is configured.
		}
		foreach ( self::pulled_options() as $pattern => $spec ) {
			if ( $pattern === $name || ( false !== strpos( $pattern, '*' ) && fnmatch( $pattern, $name ) ) ) {
				return $spec;
			}
		}
		return null;
	}

	/** Which options (or their sub-keys) hold post/term IDs. */
	public static function option_refs( $name ) {
		$refs = array(
			'page_on_front'  => 'post',
			'page_for_posts' => 'post',
			'sticky_posts'   => 'post',
			'site_icon'      => 'post',
		);
		if ( 0 === strpos( $name, 'theme_mods_' ) ) {
			return array( 'nav_menu_locations' => 'term', 'custom_logo' => 'post' );
		}
		// ACF options-page fields holding post/term IDs (image, file, gallery, relationship…).
		if ( 0 === strpos( $name, 'options_' ) && function_exists( 'acf_get_field' ) ) {
			$field = acf_get_field( (string) get_option( '_' . $name ) );
			if ( $field ) {
				if ( in_array( $field['type'], array( 'image', 'file', 'gallery', 'post_object', 'page_link', 'relationship' ), true ) ) {
					return apply_filters( 'livepull_option_refs', 'post', $name );
				}
				if ( 'taxonomy' === $field['type'] ) {
					return apply_filters( 'livepull_option_refs', 'term', $name );
				}
			}
		}
		$r = isset( $refs[ $name ] ) ? $refs[ $name ] : null;
		return apply_filters( 'livepull_option_refs', $r, $name );
	}

	public static function option_sid( $name ) {
		return md5( 'option|' . $name );
	}

	/** Every pulled option name that exists on this site. */
	public static function pulled_option_names() {
		global $wpdb;
		$names = array();
		foreach ( self::pulled_options() as $pattern => $spec ) {
			if ( false === strpos( $pattern, '*' ) ) {
				$names[] = $pattern;
				continue;
			}
			$like  = implode( '%', array_map( array( $wpdb, 'esc_like' ), explode( '*', $pattern ) ) );
			$names = array_merge(
				$names,
				(array) $wpdb->get_col(
					$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
					$like )
				)
			);
		}
		return array_values( array_filter( array_unique( $names ), function ( $n ) {
			return ! self::option_forbidden( $n );
		} ) );
	}

	/**
	 * Meta to ignore: exact keys, plus caches that page builders rewrite on every view and
	 * would otherwise show up as conflicts.
	 */
	public static function is_ignored_meta( $key ) {
		static $exact = null;
		if ( null === $exact || has_filter( 'livepull_ignored_meta_keys' ) ) {
			$exact = array_flip( self::ignored_meta_keys() );
		}
		$key = (string) $key;
		if ( isset( $exact[ $key ] ) ) {
			return true;
		}
		$patterns = apply_filters( 'livepull_ignored_meta_patterns', array(
			'/^_oembed_/',                                     // WordPress oEmbed cache
			'/^_elementor_(css|page_assets|element_cache|screenshot|controls_usage|migrations_state)/', // Elementor caches
			'/^_uag_(page_assets|css_file_name|js_file_name)/', '/^_uagb_previous_block_counts$/', // Spectra
			'/^_kad_post_(css|assets)/', '/^_kadence_blocks_(css|assets)/', // Kadence
			'/^_generateblocks_(dynamic_css|css)/', '/^generateblocks_css/', // GenerateBlocks
			'/^_et_dynamic_cached_/', '/^_et_builder_dynamic_assets/', '/^_et_pb_.*_cache/', '/^_et_builder_module_features_cache/', '/^et_enqueued_post_fonts$/', '/^_et_pb_ab_/', // Divi
			'/^_fl_builder_.*_cache/',                         // Beaver Builder
			'/^_brizy_.*(cache|compiled)/',                    // Brizy
			'/^_siteorigin_panels_(css|cache)/',               // SiteOrigin
			'/^_themeisle_gutenberg_block_(styles|stylesheet|fonts)$/', // Otter: CSS rebuilt (and re-saved) when a page is viewed
			'/^_wpsl_/', '/^_transient_/',
			// Written in the background by plugins, not by editors. List comes from
			// bin/scan-plugin-meta.py.
			// Scanners and SEO.
			'/^_cmplz_scanned_post$/',                         // Complianz cookie scanner
			'/^rank_math_internal_links_processed$/', '/^rank_math_seo_score$/', // Rank Math link counter and score
			'/^_siteseo_score$/', '/^surerank_seo_checks_last_updated$/', '/^surerank_url_inspection$/', '/^_surerank_rest_cache$/',
			'/^_relevanssi_noindex_reason$/',                  // Relevanssi search index
			'/^yoast-structured-data-blocks-images-cache$/',   // Yoast
			'/^_yarpp_(keywords|related)$/',                   // Related posts cache
			'/^_publicize_shares$/',                           // Jetpack social share results
			'/^_amp_(validated_environment|stylesheets|queried_object|php_fatal_error)$/', '/^amp_status$/', // AMP validation
			// Generated CSS and caches.
			'/^_elementor_oembed_cache$/', '/^_elementor_click_tracking$/',
			'/^_happyaddons_elements_cache(_signature)?$/', '/^_eael_widget_elements$/', '/^_pa_widget_elements$/', // Elementor add-ons: widgets used on the page
			'/^stackable_optimized_css(_raw)?$/', '/^_atomic_wind_css(_version)?$/', '/^_themeisle_gutenberg_block_has_review$/',
			'/^_uag_migration_processed$/', '/^_kb_optimizer_status$/', '/^_wphb_singular_css_status$/',
			'/^wprm_metadata_cache$/', '/^wprm_video_metadata_(refresh_lock|refresh_state|generation)$/',
			// View, like and entry counters.
			'/^views$/', '/^post_views_count$/', '/^_eael_post_view_count$/', '/^_post_like_count$/', '/^_srfm_form_views$/',
			'/^wpforms_entries_count(_previous_week)?(_skip_trends)?$/', '/^wpforms_lite_connect_form_entries_count$/', '/^wp_statistics_words_count$/',
			'/^_monsterinsights_sharedcount_(total|values)$/', '/^popup_(open_count|open_count_total|last_opened|count_reset)$/', '/^wprm_rating_count$/',
			// Image optimisers' records (the image files themselves still sync as usual).
			'/^wp-smpro-smush-data$/', '/^wp-smush-(lossy|resize_savings|pngjpg_savings|animated)$/', // Smush
			'/^_imagify_(data|status|optimization_level)$/', '/^_shortpixel_was_converted$/', '/^siteground_optimizer_/',
			'/^_wpo-(smush-(complete|info|marked|stats)|webp-conversion-complete)$/', '/^litespeed-optimize-size$/',
			'/^optml_image_data_collected$/', '/^_optimole_retryable_errors$/', '/^w3tc_imageservice(_file)?$/',
			'/^image_optimizer_metadata$/', '/^_image_optimizer_(upload_attempted|client_side_pending)$/', '/^_safe_svg_sanitized$/',
		) );
		foreach ( $patterns as $re ) {
			if ( preg_match( $re, $key ) ) {
				return true;
			}
		}
		return false;
	}

	/** Direct filesystem access (LivePull only touches files on this server: uploads and its backups). */
	public static function fs() {
		static $fs = null;
		if ( null === $fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$fs = new WP_Filesystem_Direct( null );
		}
		return $fs;
	}

	/** @param bool $local true: what this site pulls; false: what it records as a live site. */
	public static function post_type_ok( $type, $local = true ) {
		return $type && ! in_array( $type, self::excluded_post_types( $local ), true );
	}

	/** @param bool $local As post_type_ok(). */
	public static function taxonomy_ok( $tax, $local = true ) {
		return $tax && ! in_array( $tax, self::excluded_taxonomies( $local ), true );
	}

	/** Live sites: tidy the change log daily (local sites keep theirs for conflict checks). */
	public static function schedule() {
		$next = wp_next_scheduled( 'livepull_daily' );
		if ( '' === self::remote() && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'livepull_daily' );
		} elseif ( '' !== self::remote() && $next ) {
			wp_clear_scheduled_hook( 'livepull_daily' );
		}
	}

	public static function daily() {
		global $wpdb;
		if ( '' !== self::remote() ) {
			return;
		}
		$days = defined( 'LIVEPULL_LOG_DAYS' ) ? max( 7, (int) LIVEPULL_LOG_DAYS ) : 180;
		$wpdb->query( $wpdb->prepare(
			'DELETE FROM %i WHERE created_at < %s',
			self::table(),
			gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
		) );
		LivePull_Undo::tidy( true );
	}

	public static function maybe_install() {
		if ( get_option( 'livepull_version' ) !== self::VERSION ) {
			self::install();
		}
		self::detect_clone();
	}

	/** Log source for changes made by a push: "p:" and the start of the pushing site's key. */
	public static function push_tag( $site_key = null ) {
		$key = null === $site_key ? self::site_key() : (string) $site_key;
		return 'p:' . substr( preg_replace( '/[^a-f0-9]/', '', strtolower( $key ) ), 0, 8 );
	}

	public static function site_key() {
		$key = get_option( 'livepull_site_key' );
		if ( ! $key ) {
			$key = md5( wp_generate_uuid4() );
			update_option( 'livepull_site_key', $key, true );
		}
		return $key;
	}

	/** home_url() flips between http and https with the request, so normalise it. */
	public static function fingerprint() {
		$home = strtolower( (string) get_option( 'home' ) );
		$home = preg_replace( '#^https?://(www\.)?#', '', untrailingslashit( $home ) );
		return md5( $home );
	}

	/**
	 * Has this database been copied from another site?
	 *
	 * If the URL has changed, everything in the log happened on the other site and the copy
	 * already has it. Stored as a hash so a search-replace can't update it.
	 */
	public static function detect_clone() {
		$fp     = self::fingerprint();
		$stored = get_option( 'livepull_fingerprint' );
		if ( $stored === $fp ) {
			return false;
		}
		update_option( 'livepull_fingerprint', $fp, true );
		if ( ! $stored ) {
			return false; // First install.
		}
		// Fingerprints from versions before 0.4.2 used home_url() as-is (with http/https).
		$raw = untrailingslashit( (string) get_option( 'home' ) );
		$alt = preg_replace( '#^http(s?)://#', '', $raw );
		foreach ( array( $raw, 'http://' . $alt, 'https://' . $alt, 'http://www.' . $alt, 'https://www.' . $alt ) as $variant ) {
			if ( md5( $variant ) === $stored ) {
				return false;
			}
		}
		self::mark_as_clone();
		LivePull_Stats::forget(); // A copy of another site must not report as it, or inherit its choice.
		return true;
	}

	/**
	 * Deleting a spare copy of LivePull mustn't wipe the data this copy uses.
	 *
	 * Removes the spare's uninstall.php, and neutralises its queries for the rest of the
	 * request in case it still runs. If the file can't be removed the delete is stopped,
	 * because older versions also delete the backups folder.
	 *
	 * @param string $plugin Plugin file being uninstalled, relative to the plugins folder.
	 */
	public static function protect_from_other_copy( $plugin ) {
		$plugin = plugin_basename( (string) $plugin );
		if ( '.' === dirname( $plugin ) ) {
			return; // A single-file plugin: not LivePull.
		}
		$file = wp_normalize_path( WP_PLUGIN_DIR . '/' . $plugin );
		if ( wp_normalize_path( LIVEPULL_FILE ) === $file ) {
			return; // This copy itself (can't happen while it's active, but be sure).
		}
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$data = file_exists( $file ) ? get_plugin_data( $file, false, false ) : array();
		if ( empty( $data['TextDomain'] ) || 'livepull' !== $data['TextDomain'] ) {
			return; // Not LivePull.
		}
		self::$protecting = true;
		add_filter( 'query', array( __CLASS__, 'block_other_copy_cleanup' ) );
		$uninstall = dirname( $file ) . '/uninstall.php';
		if ( file_exists( $uninstall ) && wp_is_writable( dirname( $file ) ) ) {
			wp_delete_file( $uninstall );
			clearstatcache( true, $uninstall );
		}
		if ( file_exists( $uninstall ) && version_compare( isset( $data['Version'] ) ? (string) $data['Version'] : '0', '1.6.0', '<' ) ) {
			// The query filter can't stop an older version deleting the backups folder. (1.6.0+
			// checks for other copies itself.)
			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: the other copy's folder name */
						__( 'LivePull: "%s" is another copy of LivePull. Deleting it here would run its clean-up, which removes the IDs, history, settings and backups that the copy you use shares. Delete that folder by FTP or your host\'s file manager instead (or update it to LivePull 1.6.0 or later first).', 'livepull' ),
						dirname( $plugin )
					)
				),
				esc_html__( 'LivePull', 'livepull' ),
				array( 'back_link' => true )
			);
		}
	}

	/** @var bool Set while another copy of LivePull is being deleted in this request. */
	private static $protecting = false;

	/**
	 * Swap the other copy's clean-up queries for a harmless one.
	 *
	 * @param string $sql Query about to run.
	 * @return string
	 */
	public static function block_other_copy_cleanup( $sql ) {
		if ( ! self::$protecting || ! is_string( $sql ) ) {
			return $sql;
		}
		$q = strtolower( $sql );
		$wipes = ( preg_match( '/^\s*delete\b/', $q ) && false !== strpos( $q, '_livepull_id' ) )
			|| ( preg_match( '/^\s*drop\s+table\b/', $q ) && preg_match( '/livepull_log|lpulltmp_|lpullold_|lprst_/', $q ) )
			|| ( 0 === strpos( ltrim( $q ), 'delete' )
				&& preg_match( "/option_name`?\s*(=|like)\s*'(_site)?(_transient_(timeout_)?)?livepull_/", $q ) );
		return $wipes ? 'SELECT 1' : $sql;
	}

	public static function mark_as_clone() {
		global $wpdb;
		$floor = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', self::table() ) );
		update_option( 'livepull_clone_floor', $floor, false );
		update_option( 'livepull_cursor', $floor, false );
		update_option( 'livepull_site_key', md5( wp_generate_uuid4() ), true );
		update_option( 'livepull_clone_detected', gmdate( 'Y-m-d H:i:s' ), false );
		delete_option( 'livepull_conflicts' );
		delete_option( 'livepull_remote_home' );
	}

	public static function install( $backfill = true ) {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				object_type varchar(10) NOT NULL,
				sync_id char(32) NOT NULL,
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				action varchar(10) NOT NULL,
				source varchar(10) NOT NULL DEFAULT 'local',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				detail varchar(255) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY sync_id (sync_id),
				KEY source_id (source, id),
				KEY source_user (source, user_id, id)
			) {$charset};"
		);
		self::site_key();
		if ( ! get_option( 'livepull_users_since' ) ) {
			// From now on each change records who made it (changes before this say "not recorded").
			update_option( 'livepull_users_since', gmdate( 'Y-m-d H:i:s' ), false );
		}
		if ( ! get_option( 'livepull_installed' ) ) {
			global $wpdb;
			$first = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_at) FROM %i', $table ) );
			add_option( 'livepull_installed', $first ? $first : gmdate( 'Y-m-d H:i:s' ), '', false );
		}
		if ( ! get_option( 'livepull_fingerprint' ) ) {
			update_option( 'livepull_fingerprint', self::fingerprint(), true );
		}
		if ( $backfill ) {
			LivePull_Ids::backfill();
		}
		update_option( 'livepull_version', self::VERSION, true );
	}
}
