<?php
/**
 * "What's new": the changelog shipped with the plugin, shown inside WordPress.
 *
 * @package LivePull
 */

defined( 'ABSPATH' ) || exit;

final class LivePull_Changelog {

	/** Version whose changes this user has already been told about. */
	const SEEN = 'livepull_seen_version';

	public static function init() {
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
	}

	public static function url() {
		return admin_url( 'tools.php?page=livepull&view=changes' );
	}

	/** "What's new" next to "View details" on the Plugins screen. */
	public static function row_meta( $links, $file ) {
		if ( plugin_basename( LIVEPULL_FILE ) === $file && current_user_can( 'manage_options' ) ) {
			$links[] = '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'What\'s new', 'livepull' ) . '</a>';
		}
		return $links;
	}

	/**
	 * The changelog as [ version => markdown ], newest first. CHANGELOG.md if it's there,
	 * otherwise readme.txt's Changelog section.
	 */
	public static function entries() {
		$dir = dirname( LIVEPULL_FILE );
		$md  = '';
		if ( is_readable( $dir . '/CHANGELOG.md' ) ) {
			$md = (string) file_get_contents( $dir . '/CHANGELOG.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the plugin's own file.
		} elseif ( is_readable( $dir . '/readme.txt' ) ) {
			$txt = (string) file_get_contents( $dir . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the plugin's own file.
			if ( preg_match( '/^== Changelog ==\s*$(.*?)(?=^== |\z)/ms', $txt, $m ) ) {
				$md = preg_replace( '/^= (.+?) =\s*$/m', '## $1', $m[1] );
			}
		}
		$out  = array();
		$cur  = null;
		foreach ( explode( "\n", str_replace( "\r\n", "\n", $md ) ) as $line ) {
			if ( preg_match( '/^## (.+)$/', $line, $m ) ) {
				$cur         = trim( $m[1] );
				$out[ $cur ] = '';
			} elseif ( null !== $cur ) {
				$out[ $cur ] .= $line . "\n";
			}
		}
		return $out;
	}

	/** A small, safe Markdown subset: paragraphs, bullet lists, bold, italics, code, links. */
	public static function html( $md ) {
		$html = '';
		$list = false;
		foreach ( explode( "\n", (string) $md ) as $line ) {
			$line = rtrim( $line );
			if ( '' === trim( $line ) ) {
				if ( $list ) {
					$html .= '</ul>';
					$list  = false;
				}
				continue;
			}
			$text = esc_html( $line );
			$text = preg_replace_callback( '/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/', function ( $m ) {
				return '<a href="' . esc_url( html_entity_decode( $m[2] ) ) . '" target="_blank" rel="noopener">' . $m[1] . '</a>';
			}, $text );
			$text = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $text );
			$text = preg_replace( '/(?<![\w*])\*([^*]+)\*(?![\w*])/', '<em>$1</em>', $text );
			$text = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $text );
			if ( preg_match( '/^\s*[-*] (.*)$/', $text, $m ) ) {
				$html .= ( $list ? '' : '<ul>' ) . '<li>' . $m[1] . '</li>';
				$list  = true;
				continue;
			}
			if ( $list ) {
				$html .= '</ul>';
				$list  = false;
			}
			$html .= preg_match( '/^#{3,6} (.*)$/', $text, $m ) ? '<h4>' . $m[1] . '</h4>' : '<p>' . $text . '</p>';
		}
		return wp_kses_post( $html . ( $list ? '</ul>' : '' ) );
	}

	/** The "What's new" screen. */
	public static function render() {
		update_user_meta( get_current_user_id(), self::SEEN, LivePull_Config::VERSION );
		$entries = self::entries();
		?>
		<div class="wrap livepull livepull-changes">
			<h1><?php esc_html_e( 'What\'s new in LivePull', 'livepull' ); ?> <span class="livepull-version">v<?php echo esc_html( LivePull_Config::VERSION ); ?></span></h1>
			<p><a href="<?php echo esc_url( admin_url( 'tools.php?page=livepull' ) ); ?>">&larr; <?php esc_html_e( 'Back to LivePull', 'livepull' ); ?></a></p>
			<?php if ( ! $entries ) : ?>
				<p><?php esc_html_e( 'The changelog isn\'t included in this copy of the plugin.', 'livepull' ); ?></p>
			<?php endif; ?>
			<?php
			foreach ( $entries as $version => $md ) :
				$current = LivePull_Config::VERSION === $version;
				?>
				<div class="livepull-change<?php echo $current ? ' is-current' : ''; ?>">
					<h2><?php echo esc_html( $version ); ?><?php if ( $current ) : ?> <span class="livepull-badge"><?php esc_html_e( 'This version', 'livepull' ); ?></span><?php endif; ?></h2>
					<?php echo self::html( $md ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped text, then wp_kses_post(). ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/** One-time note after an update, on the LivePull screen. */
	public static function notice() {
		$seen = (string) get_user_meta( get_current_user_id(), self::SEEN, true );
		if ( '' === $seen ) { // First visit: nothing to announce.
			update_user_meta( get_current_user_id(), self::SEEN, LivePull_Config::VERSION );
			return;
		}
		if ( version_compare( $seen, LivePull_Config::VERSION, '>=' ) ) {
			return;
		}
		update_user_meta( get_current_user_id(), self::SEEN, LivePull_Config::VERSION );
		?>
		<div class="notice notice-info is-dismissible"><p>
			<?php
			/* translators: %s: version number */
			echo esc_html( sprintf( __( 'LivePull was updated to %s.', 'livepull' ), LivePull_Config::VERSION ) );
			?>
			<a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'See what\'s new', 'livepull' ); ?></a>
		</p></div>
		<?php
	}
}
