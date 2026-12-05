<?php
defined( 'ABSPATH' ) || exit;

/**
 * Optional, anonymous usage stats. Off until an administrator switches it on (Tools → LivePull
 * → Settings, or `wp livepull stats on`). While it is on, WordPress sends one small message a
 * week to LivePull's author with a random site ID and a few version numbers, so he can see how
 * many sites use which versions. See the "Usage stats" section of the README for the exact list.
 *
 * Never sent: the site address, any email address, any content, any user, any setting values.
 *
 * wp-config.php:
 *   LIVEPULL_DISABLE_STATS   true: stats stay off whatever was chosen, and nothing is ever sent.
 *   LIVEPULL_STATS_ENDPOINT  (optional) your own https address to receive the message instead.
 * Filter:
 *   livepull_stats_endpoint  same as the constant; only https addresses are used.
 */
final class LivePull_Stats {

	const HOOK     = 'livepull_stats_ping';
	const ON       = 'livepull_stats_on';
	const ID       = 'livepull_stats_id';
	const ASKED    = 'livepull_stats_asked';
	const LAST     = 'livepull_stats_last';
	const ENDPOINT = 'https://alexmwebdesign.co.uk/wp-json/livepull-stats/v1/ping';

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'send' ) );
		add_action( 'init', array( __CLASS__, 'ensure' ), 20 );
	}

	/** LIVEPULL_DISABLE_STATS in wp-config.php overrides the setting. */
	public static function forced_off() {
		return defined( 'LIVEPULL_DISABLE_STATS' ) && LIVEPULL_DISABLE_STATS;
	}

	/** Has an administrator switched stats on (and nothing forces them off)? */
	public static function enabled() {
		return ! self::forced_off() && '1' === get_option( self::ON, '' );
	}

	/**
	 * Switch stats on or off. Off removes the scheduled event, so nothing more is sent.
	 *
	 * @param bool $on Whether to share anonymous usage stats.
	 */
	public static function set( $on ) {
		update_option( self::ASKED, '1', false );
		if ( $on ) {
			update_option( self::ON, '1', false );
			self::site_id();
		} else {
			delete_option( self::ON );
		}
		self::ensure();
	}

	/** Keep the weekly event in step with the setting (cron lists get replaced by copies and restores). */
	public static function ensure() {
		$next = wp_next_scheduled( self::HOOK );
		if ( self::enabled() && ! $next ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'weekly', self::HOOK );
		} elseif ( ! self::enabled() && $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/** Forget everything: used when this database turns out to be a copy of another site's. */
	public static function forget() {
		wp_clear_scheduled_hook( self::HOOK );
		foreach ( array( self::ON, self::ID, self::ASKED, self::LAST ) as $o ) {
			delete_option( $o );
		}
	}

	/** Random ID made once and kept. Never derived from the site address or anything else. */
	public static function site_id() {
		$id = (string) get_option( self::ID, '' );
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id ) ) {
			$id = wp_generate_uuid4();
			update_option( self::ID, $id, false );
		}
		return $id;
	}

	/** Where the message goes: https only, otherwise nothing is sent. */
	public static function endpoint() {
		$url   = defined( 'LIVEPULL_STATS_ENDPOINT' ) ? (string) LIVEPULL_STATS_ENDPOINT : self::ENDPOINT;
		$url   = (string) apply_filters( 'livepull_stats_endpoint', $url );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! isset( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		return $url;
	}

	/** The exact message that is sent. Nothing else is added to it. */
	public static function payload() {
		$role = LivePull_Config::role();
		return array(
			'site_id'   => self::site_id(),
			'livepull'  => LivePull_Config::VERSION,
			'edition'   => class_exists( 'LivePull_Updater', false ) ? 'github' : 'wordpress-org',
			'wp'        => preg_replace( '/[^0-9A-Za-z.\-]/', '', (string) get_bloginfo( 'version' ) ),
			'php'       => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
			'role'      => '' === $role ? 'unknown' : $role,
			'pull'      => 'live' === $role || ( 'local' === $role && '' !== LivePull_Config::remote() ),
			'push'      => LivePull_Push::enabled() || ! empty( LivePull_Pusher::remote() ),
			'full_copy' => LivePull_Full::allowed(),
		);
	}

	/** The wp-cron job: send the message, in the background, without waiting for an answer. */
	public static function send() {
		if ( ! self::enabled() ) {
			return false;
		}
		$url = self::endpoint();
		if ( '' === $url ) {
			return false;
		}
		update_option( self::LAST, time(), false );
		wp_remote_post(
			$url,
			array(
				'timeout'     => 5,
				'blocking'    => false,
				'redirection' => 0,
				'sslverify'   => true,
				// WordPress's default User-Agent contains the site address; this one doesn't.
				'user-agent'  => 'LivePull/' . LivePull_Config::VERSION,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'cookies'     => array(),
				'body'        => wp_json_encode( self::payload() ),
			)
		);
		return true;
	}

	/** Time of the last message, or 0. */
	public static function last_sent() {
		return (int) get_option( self::LAST, 0 );
	}

	/** One plain sentence saying what is sent (shown next to the setting and in the notice). */
	public static function sentence() {
		return __( 'Once a week LivePull sends a random site ID, its own version, WordPress and PHP versions, whether this is the live site or a copy, and whether pull, push and full copy are set up, to alexmwebdesign.co.uk. It never sends your site address, emails, content or settings.', 'livepull' );
	}

	/* ========================================================= Admin notice */

	/** Ask once, on LivePull's own screen, and only administrators. Answering (either way) ends it. */
	public static function maybe_ask() {
		if ( self::forced_off() || get_option( self::ASKED, '' ) || ! current_user_can( LivePull_Admin::CAP ) ) {
			return;
		}
		?>
		<div class="notice notice-info livepull-stats-ask">
			<p><strong><?php esc_html_e( 'Help improve LivePull?', 'livepull' ); ?></strong> <?php echo esc_html( self::sentence() ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'livepull_save' ); ?>
				<input type="hidden" name="action" value="livepull_save">
				<input type="hidden" name="do" value="stats">
				<p>
					<button class="button button-primary" name="stats" value="on"><?php esc_html_e( 'Yes, share anonymous usage stats', 'livepull' ); ?></button>
					<button class="button" name="stats" value="off"><?php esc_html_e( 'No thanks', 'livepull' ); ?></button>
				</p>
			</form>
		</div>
		<?php
	}
}
