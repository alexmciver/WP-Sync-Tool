<?php
defined( 'ABSPATH' ) || exit;

/** Tools → LivePull Stats, and a small dashboard box. Administrators only. */
final class LPStats_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'widget' ) );
	}

	public static function menu() {
		add_management_page( 'LivePull Stats', 'LivePull Stats', 'manage_options', 'livepull-stats', array( __CLASS__, 'render' ) );
	}

	public static function widget() {
		if ( current_user_can( 'manage_options' ) ) {
			wp_add_dashboard_widget( 'lpstats', 'LivePull sites', array( __CLASS__, 'render_widget' ) );
		}
	}

	public static function render_widget() {
		$t = LPStats_Store::totals();
		echo '<p><strong>' . (int) $t['active'] . '</strong> active in the last 14 days &middot; <strong>' . (int) $t['new_week'] . '</strong> new this week &middot; ' . (int) $t['total'] . ' ever.</p>';
		echo '<p><a href="' . esc_url( admin_url( 'tools.php?page=livepull-stats' ) ) . '">All the numbers</a></p>';
	}

	/** One small table: value, sites, share of active sites. */
	private static function table( $title, array $rows, $active ) {
		echo '<div class="card" style="max-width:340px;display:inline-block;vertical-align:top;margin-right:16px"><h2 style="margin-top:0">' . esc_html( $title ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>No data yet.</p></div>';
			return;
		}
		echo '<table class="widefat striped"><tbody>';
		foreach ( $rows as $value => $n ) {
			echo '<tr><td>' . esc_html( (string) $value ) . '</td><td>' . (int) $n . '</td><td>' . esc_html( $active ? round( 100 * $n / $active ) . '%' : '' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$t      = LPStats_Store::totals();
		$active = $t['active'];
		?>
		<div class="wrap">
			<h1>LivePull Stats</h1>
			<p>Sites that switched on anonymous usage stats in LivePull and have sent a message. "Active" means one in the last 14 days. These are only the sites that opted in, so the real number of users is higher. Nothing here identifies a site: no address, no email, no IP address.</p>
			<div class="card" style="max-width:none">
				<p style="font-size:15px;margin:0">
					<strong style="font-size:28px"><?php echo (int) $active; ?></strong> active sites &nbsp;&middot;&nbsp;
					<strong style="font-size:28px"><?php echo (int) $t['total']; ?></strong> ever &nbsp;&middot;&nbsp;
					<strong style="font-size:28px"><?php echo (int) $t['new_week']; ?></strong> new in the last 7 days
				</p>
			</div>
			<h2>Active sites by</h2>
			<?php
			self::table( 'LivePull version', LPStats_Store::breakdown( 'livepull' ), $active );
			self::table( 'WordPress version', LPStats_Store::breakdown( 'wp' ), $active );
			self::table( 'PHP version', LPStats_Store::breakdown( 'php' ), $active );
			self::table( 'Role', LPStats_Store::breakdown( 'role' ), $active );
			self::table( 'Edition', LPStats_Store::breakdown( 'edition' ), $active );
			$f = LPStats_Store::features();
			self::table(
				'Set up on the site',
				array(
					'Pull' => $f['pull'],
					'Push' => $f['push'],
					'Full copy allowed' => $f['full_copy'],
				),
				$active
			);
			?>
			<h2>New sites per week</h2>
			<table class="widefat striped" style="max-width:420px"><thead><tr><th>Seven days from</th><th>New sites</th></tr></thead><tbody>
			<?php foreach ( LPStats_Store::new_per_week( 12 ) as $w ) : ?>
				<tr><td><?php echo esc_html( wp_date( 'D j M Y', $w['from'] ) ); ?></td><td><?php echo (int) $w['count']; ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
		</div>
		<?php
	}
}
