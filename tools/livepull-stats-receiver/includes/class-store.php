<?php
defined( 'ABSPATH' ) || exit;

// The table is this plugin's own; every query goes through $wpdb with prepared values. Results
// are not cached on purpose: the admin page must show the table as it is right now.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * One row per LivePull site (by its random ID): versions, role, edition, first and last time
 * seen. Nothing else is ever stored: no IP address, no user agent, no site address.
 */
final class LPStats_Store {

	const DB_VERSION = '1';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'livepull_stats';
	}

	public static function maybe_install() {
		if ( get_option( 'lpstats_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
				uuid char(36) NOT NULL,
				livepull varchar(24) NOT NULL DEFAULT '',
				edition varchar(16) NOT NULL DEFAULT '',
				wp varchar(24) NOT NULL DEFAULT '',
				php varchar(16) NOT NULL DEFAULT '',
				role varchar(10) NOT NULL DEFAULT '',
				pull tinyint(1) NOT NULL DEFAULT 0,
				push tinyint(1) NOT NULL DEFAULT 0,
				full_copy tinyint(1) NOT NULL DEFAULT 0,
				first_seen datetime NOT NULL,
				last_seen datetime NOT NULL,
				PRIMARY KEY  (uuid),
				KEY last_seen (last_seen),
				KEY first_seen (first_seen)
			) {$charset};"
		);
		update_option( 'lpstats_db_version', self::DB_VERSION, true );
	}

	/**
	 * Add the site, or update the one with this ID. first_seen is never changed.
	 *
	 * @param array $d Validated fields from LPStats_Rest::clean().
	 * @return bool Whether a row was written.
	 */
	public static function upsert( array $d ) {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$ok  = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (uuid, livepull, edition, wp, php, role, pull, push, full_copy, first_seen, last_seen)
				VALUES (%s, %s, %s, %s, %s, %s, %d, %d, %d, %s, %s)
				ON DUPLICATE KEY UPDATE livepull = VALUES(livepull), edition = VALUES(edition), wp = VALUES(wp), php = VALUES(php), role = VALUES(role), pull = VALUES(pull), push = VALUES(push), full_copy = VALUES(full_copy), last_seen = VALUES(last_seen)',
				self::table(),
				$d['site_id'],
				$d['livepull'],
				$d['edition'],
				$d['wp'],
				$d['php'],
				$d['role'],
				$d['pull'] ? 1 : 0,
				$d['push'] ? 1 : 0,
				$d['full_copy'] ? 1 : 0,
				$now,
				$now
			)
		);
		return false !== $ok;
	}

	/** Is this ID already in the table? */
	public static function known( $uuid ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE uuid = %s', self::table(), $uuid ) );
	}

	/** Cut-off for "active": seen within the last 14 days. */
	public static function active_since() {
		return gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS );
	}

	/** @return array{active:int,total:int,new_week:int} */
	public static function totals() {
		global $wpdb;
		$t = self::table();
		return array(
			'active'   => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE last_seen >= %s', $t, self::active_since() ) ),
			'total'    => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $t ) ),
			'new_week' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE first_seen >= %s', $t, gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ) ),
		);
	}

	/**
	 * Active sites grouped by a column.
	 *
	 * @param string $by One of livepull, edition, wp, php, role.
	 * @return array<string,int> value => sites, most first.
	 */
	public static function breakdown( $by ) {
		global $wpdb;
		$since = self::active_since();
		if ( 'wp' === $by || 'php' === $by ) { // Group by major.minor: 6.9.1 and 6.9 are one line.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT SUBSTRING_INDEX(%i, %s, 2) AS v, COUNT(*) AS n FROM %i WHERE last_seen >= %s GROUP BY v ORDER BY n DESC, v DESC', $by, '.', self::table(), $since ), ARRAY_A );
		} elseif ( in_array( $by, array( 'livepull', 'edition', 'role' ), true ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %i AS v, COUNT(*) AS n FROM %i WHERE last_seen >= %s GROUP BY v ORDER BY n DESC, v DESC', $by, self::table(), $since ), ARRAY_A );
		} else {
			return array();
		}
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ '' === $r['v'] ? 'unknown' : $r['v'] ] = (int) $r['n'];
		}
		return $out;
	}

	/** Active sites that have pull, push or full copy set up. @return array<string,int> */
	public static function features() {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT SUM(pull) AS pull, SUM(push) AS push, SUM(full_copy) AS full_copy FROM %i WHERE last_seen >= %s', self::table(), self::active_since() ), ARRAY_A );
		return array(
			'pull'      => (int) ( $r['pull'] ?? 0 ),
			'push'      => (int) ( $r['push'] ?? 0 ),
			'full_copy' => (int) ( $r['full_copy'] ?? 0 ),
		);
	}

	/**
	 * New sites per week, newest week first: seven-day blocks counted back from now.
	 *
	 * @param int $weeks How many weeks.
	 * @return array<int,array{from:int,count:int}> Each week's start (Unix time) and new sites.
	 */
	public static function new_per_week( $weeks = 12 ) {
		global $wpdb;
		$now   = time();
		$weeks = max( 1, (int) $weeks );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( 'SELECT FLOOR(TIMESTAMPDIFF(SECOND, first_seen, %s) / %d) AS w, COUNT(*) AS n FROM %i WHERE first_seen >= %s GROUP BY w', gmdate( 'Y-m-d H:i:s', $now ), 7 * DAY_IN_SECONDS, self::table(), gmdate( 'Y-m-d H:i:s', $now - $weeks * 7 * DAY_IN_SECONDS ) ),
			ARRAY_A
		);
		$by = array();
		foreach ( (array) $rows as $r ) {
			$by[ max( 0, (int) $r['w'] ) ] = (int) $r['n'];
		}
		$out = array();
		for ( $i = 0; $i < $weeks; $i++ ) {
			$out[] = array( 'from' => $now - ( $i + 1 ) * 7 * DAY_IN_SECONDS, 'count' => isset( $by[ $i ] ) ? $by[ $i ] : 0 );
		}
		return $out;
	}
}
