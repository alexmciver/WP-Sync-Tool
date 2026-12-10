<?php
/**
 * Quiet copies: a local or staging copy of live mustn't talk to the outside world as if it
 * were live. Copy everything brings every plugin's settings, so without this a copy would:
 * - send page views and conversions to the client's real Google Analytics, Tag Manager, ads
 *   and other trackers (skewing their figures, and firing "purchase" events for test orders);
 * - email real customers (order and renewal emails, abandoned-cart reminders, newsletters)
 *   through the client's SMTP settings.
 *
 * On a copy (a site connected to a live site), LivePull removes tracking scripts from pages
 * and holds outgoing email (listed under Settings instead of sent). Both are on by default and
 * can be switched off under Settings, or with constants in wp-config.php:
 * LIVEPULL_BLOCK_TRACKING and LIVEPULL_HOLD_EMAIL (true or false). Live is never affected.
 *
 * @package LivePull
 */

defined( 'ABSPATH' ) || exit;

final class LivePull_Quiet {

	/** Held emails kept for the list under Settings (newest first). */
	const HELD = 'livepull_held_emails';

	/** Set while LivePull sends its own notices (failed pulls, pushes): those still go. */
	private static $own = false;

	public static function init() {
		if ( ! self::is_copy() ) {
			return;
		}
		if ( self::blocking_tracking() ) {
			// Site Kit has its own switches for its tags.
			foreach ( array( 'googlesitekit_analytics-4_tag_blocked', 'googlesitekit_tagmanager_tag_blocked', 'googlesitekit_ads_tag_blocked', 'googlesitekit_adsense_tag_blocked' ) as $f ) {
				add_filter( $f, '__return_true' );
			}
			add_action( 'template_redirect', array( __CLASS__, 'start_page' ), 0 );
		}
		if ( self::holding_email() ) {
			add_filter( 'pre_wp_mail', array( __CLASS__, 'hold' ), PHP_INT_MAX - 1, 2 );
			add_action( 'phpmailer_init', array( __CLASS__, 'backstop' ), PHP_INT_MAX );
			add_action( 'admin_bar_menu', array( __CLASS__, 'bar' ), 100 );
		}
	}

	/**
	 * A local or staging copy: connected to a live site at a different address, and still at the
	 * address it had when it was connected. A copy moved to production (with a migration plugin,
	 * or a host's "push staging to live") keeps the connection but not the address, so it's never
	 * mistaken for a copy and its email and tracking work normally.
	 */
	public static function is_copy() {
		if ( 'local' !== LivePull_Config::role() ) {
			return false;
		}
		$here = self::host( home_url() );
		if ( '' === $here || self::host( LivePull_Config::remote() ) === $here ) {
			return false; // It is the live site.
		}
		$saved = (string) get_option( 'livepull_copy_home', '' );
		if ( '' === $saved ) {
			update_option( 'livepull_copy_home', $here, false ); // Connected before LivePull noted it.
			return true;
		}
		return $saved === $here;
	}

	/** Note this copy's own address (when it connects to live). */
	public static function remember_home() {
		update_option( 'livepull_copy_home', self::host( home_url() ), false );
	}

	private static function host( $url ) {
		$h    = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		$port = (string) wp_parse_url( (string) $url, PHP_URL_PORT );
		$p    = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		return ( 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : $h ) . ( '' !== $port ? ':' . $port : '' ) . untrailingslashit( $p );
	}

	public static function blocking_tracking() {
		if ( defined( 'LIVEPULL_BLOCK_TRACKING' ) ) {
			return (bool) LIVEPULL_BLOCK_TRACKING;
		}
		return 'off' !== get_option( 'livepull_block_tracking', 'on' );
	}

	public static function holding_email() {
		if ( defined( 'LIVEPULL_HOLD_EMAIL' ) ) {
			return (bool) LIVEPULL_HOLD_EMAIL;
		}
		return 'off' !== get_option( 'livepull_hold_email', 'on' );
	}

	/* -------------------------------------------------------------- Tracking */

	/** Front-end pages only: buffer the page and take tracking out of it. */
	public static function start_page() {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_feed() || is_robots() ) {
			return;
		}
		ob_start( array( __CLASS__, 'strip' ) );
	}

	/** Script and image addresses of trackers (analytics, tag managers, ad pixels, session recorders). */
	private static function hosts() {
		$hosts = array(
			'googletagmanager.com', 'google-analytics.com', 'analytics.google.com', 'googleadservices.com', 'googlesyndication.com', 'doubleclick.net',
			'connect.facebook.net', 'facebook.com/tr', 'static.hotjar.com', 'script.hotjar.com', 'clarity.ms', 'analytics.tiktok.com',
			'snap.licdn.com', 'px.ads.linkedin.com', 'bat.bing.com', 'static.ads-twitter.com', 'analytics.twitter.com', 'sc-static.net',
			'ct.pinterest.com', 's.pinimg.com/ct', 'js.hs-analytics.net', 'js.hs-scripts.com', 'plausible.io', 'cdn.usefathom.com',
			'cdn.segment.com', 'cdn.mxpnl.com', 'cdn.heapanalytics.com', 'static.klaviyo.com/onsite', 'a.klaviyo.com', 'cdn.matomo.cloud',
			'stats.wp.com', 'pixel.wp.com', 'mc.yandex.ru', 'cdn.amplitude.com', 'fullstory.com/s/fs.js', 'cdn.mouseflow.com', 'luckyorange',
		);
		/** Tracker addresses taken out of pages on a copy (add your own, e.g. a self-hosted Matomo). */
		return (array) apply_filters( 'livepull_tracking_hosts', $hosts );
	}

	/** Inline code that starts a tracker. */
	private static function inline_signs() {
		return (array) apply_filters(
			'livepull_tracking_inline',
			array( 'gtag(', 'googletagmanager.com', 'google-analytics.com', 'GoogleAnalyticsObject', 'dataLayer.push', 'fbq(', 'fbevents.js', '_fbq', 'hotjar', 'hjid', 'clarity.ms', 'ttq.load', 'ttq.page', '_linkedin_partner_id', 'uetq', 'twq(', 'pintrk(', 'snaptr(', '_paq.push', 'plausible(', 'mixpanel.init', 'heap.load', 'analytics.load(', 'klaviyo', 'window._hsq', '_stq.push' )
		);
	}

	/**
	 * Take tracking scripts, pixels and tag manager frames out of a page. Each is replaced by a
	 * short comment, so it's easy to see on a copy what was taken out.
	 *
	 * @param string $html The page.
	 * @return string
	 */
	public static function strip( $html ) {
		if ( ! is_string( $html ) || '' === $html || false === stripos( $html, '<html' ) ) {
			return $html; // Not a page (an image, JSON, a fragment): leave it.
		}
		$hosts = array_map(
			function ( $h ) {
				return preg_quote( $h, '#' );
			},
			self::hosts()
		);
		$by_host = '#(' . implode( '|', $hosts ) . ')#i';
		$signs   = self::inline_signs();
		// Code that called a tracker still finds it there (doing nothing), so nothing else breaks.
		$stub    = '<script>window.dataLayer=window.dataLayer||[];window.gtag=window.gtag||function(){};window.fbq=window.fbq||function(){};window._hsq=window._hsq||[];window._paq=window._paq||[];window._stq=window._stq||[];window.ttq=window.ttq||{track:function(){},page:function(){},load:function(){}};</script>';
		$note    = '<!-- LivePull: tracking taken out on this copy -->';
		$count   = 0;
		$orig    = $html;
		$out     = preg_replace_callback(
			'#<script\b([^>]*)>(.*?)</script>#is',
			function ( $m ) use ( $by_host, $signs, $note, &$count ) {
				if ( preg_match( '#\bsrc\s*=\s*["\']?([^"\'\s>]+)#i', $m[1], $src ) && preg_match( $by_host, $src[1] ) ) {
					$count++;
					return $note;
				}
				if ( preg_match( '#type\s*=\s*["\']?application/(ld\+)?json#i', $m[1] ) || preg_match( '#\bid\s*=\s*["\']?[^"\'\s>]*-js-(extra|before|after)#i', $m[1] ) || strlen( $m[2] ) > 20000 ) {
					return $m[0]; // Structured data, a plugin's own settings, or a big bundle: not a tracker snippet.
				}
				foreach ( $signs as $s ) {
					if ( '' !== $s && false !== stripos( $m[2], $s ) ) {
						$count++;
						return $note;
					}
				}
				return $m[0];
			},
			$html
		);
		if ( ! is_string( $out ) ) {
			return $orig; // The page was too much to check: leave it as it is rather than risk it.
		}
		$html = $out;
		// Tag manager frames and tracking pixels in <noscript>, and pixel images or links to trackers' scripts.
		$out = preg_replace_callback(
			'#<noscript\b[^>]*>(.*?)</noscript>#is',
			function ( $m ) use ( $by_host, $note, &$count ) {
				if ( preg_match( $by_host, $m[1] ) ) {
					$count++;
					return $note;
				}
				return $m[0];
			},
			$html
		);
		if ( ! is_string( $out ) ) {
			return $orig;
		}
		$html = $out;
		$out  = preg_replace_callback(
			'#<(img|iframe|link)\b[^>]*\b(src|href)\s*=\s*["\']?[^"\'\s>]+[^>]*>#i',
			function ( $m ) use ( $by_host, $note, &$count ) {
				if ( preg_match( '#\b(?:src|href)\s*=\s*["\']?([^"\'\s>]+)#i', $m[0], $u ) && preg_match( $by_host, $u[1] ) && ( 'link' !== strtolower( $m[1] ) || preg_match( '#rel\s*=\s*["\']?(preload|prefetch|modulepreload)#i', $m[0] ) ) ) {
					$count++;
					return $note;
				}
				return $m[0];
			},
			$html
		);
		if ( ! is_string( $out ) ) {
			return $orig;
		}
		if ( $count ) {
			// The stub goes before the page's first script, so anything that calls a tracker later finds it.
			$at  = stripos( $out, '<script' );
			$out = false === $at ? $out : substr( $out, 0, $at ) . $stub . substr( $out, $at );
		}
		return $out;
	}

	/* ----------------------------------------------------------------- Email */

	/**
	 * Hold an email on a copy: listed under Settings instead of sent. Reports "sent", so forms
	 * and shops carry on as if it had gone.
	 *
	 * @param null|bool $pre  Another filter's answer.
	 * @param array     $atts to, subject, message, headers, attachments.
	 * @return null|bool
	 */
	public static function hold( $pre, $atts ) {
		if ( null !== $pre || self::$own ) {
			return $pre;
		}
		$to   = isset( $atts['to'] ) ? ( is_array( $atts['to'] ) ? implode( ', ', $atts['to'] ) : (string) $atts['to'] ) : '';
		$list = get_option( self::HELD, array() );
		$list = is_array( $list ) ? $list : array();
		array_unshift(
			$list,
			array(
				'time'    => time(),
				'to'      => LivePull_Logger::cut( sanitize_text_field( $to ), 200 ),
				'subject' => LivePull_Logger::cut( sanitize_text_field( isset( $atts['subject'] ) ? (string) $atts['subject'] : '' ), 200 ),
				// A preview only, without links' query strings (password-reset and login keys).
				'body'    => LivePull_Logger::cut( LivePull_Config::scrub( trim( wp_strip_all_tags( isset( $atts['message'] ) ? (string) $atts['message'] : '' ) ) ), 300 ),
			)
		);
		update_option( self::HELD, array_slice( $list, 0, 50 ), false );
		return true;
	}

	/** Backstop for mail sent without wp_mail()'s filters: nobody to send it to. */
	public static function backstop( $phpmailer ) {
		if ( self::$own || ! is_object( $phpmailer ) || ! method_exists( $phpmailer, 'clearAllRecipients' ) ) {
			return;
		}
		$to = method_exists( $phpmailer, 'getToAddresses' ) ? implode( ', ', array_map( function ( $a ) { return (string) $a[0]; }, (array) $phpmailer->getToAddresses() ) ) : '';
		self::hold( null, array( 'to' => $to, 'subject' => isset( $phpmailer->Subject ) ? $phpmailer->Subject : '', 'message' => '' ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property.
		$phpmailer->clearAllRecipients();
	}

	/**
	 * Send one of LivePull's own notices (they go to this site's administrator, so they're allowed
	 * through on a copy).
	 */
	public static function send_own( $to, $subject, $body ) {
		self::$own = true;
		try {
			return wp_mail( $to, $subject, $body );
		} finally {
			self::$own = false;
		}
	}

	/** A note in the admin bar on every screen, so it's never a surprise that email is held. */
	public static function bar( $bar ) {
		if ( ! current_user_can( 'manage_options' ) || ! is_object( $bar ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'livepull-quiet',
				/* translators: %d: emails held */
				'title' => esc_html( sprintf( _n( 'Copy: email held (%d)', 'Copy: email held (%d)', count( self::held() ), 'livepull' ), count( self::held() ) ) ),
				'href'  => admin_url( 'admin.php?page=livepull&tab=settings#livepull-quiet' ),
			)
		);
	}

	/** Forget the held emails (Settings → Clear). */
	public static function clear() {
		delete_option( self::HELD );
	}

	/** Held emails, newest first. */
	public static function held() {
		$list = get_option( self::HELD, array() );
		return is_array( $list ) ? $list : array();
	}
}
