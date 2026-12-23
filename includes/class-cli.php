<?php
defined( 'ABSPATH' ) || exit;

// Direct queries on purpose, and nothing here should be cached.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Pull content changes from the live site into this local copy.
 * Same engine as LivePull in WP admin.
 *
 * ## EXAMPLES
 *
 *     wp livepull status
 *     wp livepull pull --dry-run
 *     wp livepull pull
 *     wp livepull conflicts
 *     wp livepull take 512
 */
class LivePull_CLI {

	/**
	 * Create the log table and give all existing content a sync ID. Safe to re-run.
	 *
	 * @subcommand init
	 */
	public function init_( $args, $assoc ) {
		LivePull_Config::install( false );
		$r = LivePull_Ids::backfill();
		WP_CLI::success( sprintf( 'Ready. Newly stamped: %d posts, %d terms. Duplicates fixed: %d.', $r['posts'], $r['terms'], $r['dupes'] ) );
	}

	/**
	 * Connect this site to live (alternative to wp-config constants or the admin screen).
	 *
	 * ## OPTIONS
	 *
	 * <code-or-url>
	 * : The connection code from the live site's LivePull screen (or its URL).
	 *
	 * [<key>]
	 * : The key, if you gave a URL instead of a connection code.
	 */
	public function connect( $args, $assoc ) {
		if ( defined( 'LIVEPULL_REMOTE' ) ) {
			WP_CLI::error( 'LIVEPULL_REMOTE is set in wp-config.php; change it there.' );
		}
		require_once __DIR__ . '/class-admin.php';
		$code = LivePull_Admin::parse_code( $args[0] );
		if ( $code ) {
			list( $url, $key ) = $code;
		} elseif ( isset( $args[1] ) ) {
			list( $url, $key ) = array( untrailingslashit( esc_url_raw( $args[0] ) ), trim( $args[1] ) );
		} else {
			WP_CLI::error( 'Give the connection code from live, or its URL followed by the key.' );
		}
		update_option( 'livepull_remote', $url, false );
		LivePull_Quiet::remember_home();
		update_option( 'livepull_remote_secret', $key, false );
		$this->status( array(), array() );
	}

	/**
	 * Check the connection to live and show what's pending.
	 */
	public function status( $args, $assoc ) {
		$notices = array();
		$remote  = LivePull_Puller::connect( $notices );
		if ( is_wp_error( $remote ) ) {
			WP_CLI::error( $remote->get_error_message() );
		}
		foreach ( $notices as $n ) {
			WP_CLI::log( WP_CLI::colorize( '%B' . $n . '%n' ) );
		}
		$cursor = (int) get_option( 'livepull_cursor', 0 );
		$last   = get_option( 'livepull_last_pull' );
		WP_CLI::log( 'Live site:        ' . $remote['home'] . ' (LivePull ' . $remote['version'] . ')' );
		WP_CLI::log( 'This site:        ' . home_url() );
		WP_CLI::log( 'Last pull:        ' . ( $last ? $last . ' UTC' : 'never' ) );
		WP_CLI::log( 'Changes waiting on live:           ' . ( isset( $remote['waiting'] ) && null !== $remote['waiting'] ? (int) $remote['waiting'] : max( 0, (int) $remote['last_id'] - $cursor ) ) );
		WP_CLI::log( 'Changed here since last pulled:    ' . count( LivePull_Importer::locally_changed() ) );
		WP_CLI::log( 'Unresolved conflicts:              ' . count( LivePull_Puller::conflicts() ) );
	}

	/**
	 * Pull new and changed content from live.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show what would happen without changing anything.
	 *
	 * [--theirs]
	 * : On conflict, take live's version (overwrites your local edits to those items).
	 *
	 * [--since=<date>]
	 * : Catch-up mode (YYYY-MM-DD). Pulls everything modified on live since this date, for when
	 * your local copy was made before LivePull was installed on live.
	 *
	 * [--from=<log-id>]
	 * : Start from this live log ID instead of where the last pull finished (0 = from the beginning).
	 *
	 * [--redownload-media]
	 * : Download media files even if they already exist locally.
	 *
	 * [--no-url-replace]
	 * : Keep live URLs in content instead of rewriting them to this site's URL.
	 *
	 * [--skip-backup]
	 * : Don't back up the local database before pulling.
	 *
	 * [--force]
	 * : Ignore the "another pull is running" lock.
	 *
	 * [--exclude=<keys>]
	 * : Comma-separated item keys (shown by --dry-run) to hold back this time. Held items are
	 * offered again later; see `wp livepull held`.
	 *
	 * [--include-held=<keys>]
	 * : Comma-separated held-back item keys to pull now, or "all".
	 *
	 * [--by=<name>]
	 * : Only changes made on live by this person (their display name, as --dry-run shows it).
	 * Everything else is held back for a later pull.
	 *
	 * ## EXAMPLES
	 *
	 *     wp livepull pull --dry-run
	 *     wp livepull pull
	 *     wp livepull pull --since=2026-10-01
	 *     wp livepull pull --exclude=post:0123456789abcdef0123456789abcdef
	 *     wp livepull pull --include-held=all
	 */
	public function pull( $args, $assoc ) {
		$flag  = function ( $k, $d = false ) use ( $assoc ) {
			return \WP_CLI\Utils\get_flag_value( $assoc, $k, $d );
		};
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			WP_CLI::warning( 'Running without an administrator, so scripts and other code in pulled content are removed (WordPress\'s HTML filter). Add --user=<admin> to pull content as live has it.' );
		}
		$state = LivePull_Puller::start( array(
			'dry_run'     => $flag( 'dry-run' ),
			'theirs'      => $flag( 'theirs' ),
			'since'       => isset( $assoc['since'] ) ? $assoc['since'] : '',
			'from'        => isset( $assoc['from'] ) ? (int) $assoc['from'] : null,
			'skip_backup' => $flag( 'skip-backup' ),
			'redownload'  => $flag( 'redownload-media' ),
			'url_replace' => $flag( 'url-replace', true ),
			'force'       => $flag( 'force' ),
			'exclude'     => isset( $assoc['exclude'] ) ? array_map( 'trim', explode( ',', $assoc['exclude'] ) ) : array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- LivePull's own pull option, not a get_posts() query.
			'include_held' => isset( $assoc['include-held'] )
				? ( 'all' === $assoc['include-held'] ? array_keys( LivePull_Puller::held() ) : array_map( 'trim', explode( ',', $assoc['include-held'] ) ) )
				: array(),
			'source'      => 'cli',
			'only_by'     => isset( $assoc['by'] ) ? (string) $assoc['by'] : null,
		) );
		if ( is_wp_error( $state ) ) {
			WP_CLI::error( $state->get_error_message() );
		}
		foreach ( $state['notices'] as $n ) {
			WP_CLI::log( WP_CLI::colorize( '%B' . $n . '%n' ) );
		}
		$shown_backup = false;
		do {
			$state = LivePull_Puller::step( $state, 5 );
			if ( is_wp_error( $state ) ) {
				WP_CLI::error( $state->get_error_message() );
			}
			if ( ! $shown_backup && $state['backup_file'] ) {
				WP_CLI::log( 'Backup: ' . $state['backup_file'] );
				$shown_backup = true;
			}
			$r = $state['report'];
			WP_CLI::log( sprintf(
				'%s · %d new, %d updated, %d deleted, %d conflicts, %d files',
				$state['activity'],
				count( $r['created'] ),
				count( $r['updated'] ),
				count( $r['deleted'] ),
				count( $r['conflicts'] ),
				$r['files']
			) );
		} while ( ! $state['done'] );

		$this->print_report( $state['report'], $state['opts']['dry_run'] );
		if ( $state['opts']['dry_run'] && $state['preview'] ) {
			WP_CLI::log( '' );
			WP_CLI::log( 'Item keys (use with --exclude or --include-held):' );
			\WP_CLI\Utils\format_items( 'table', array_map( function ( $p ) {
				$action = 'match' === $p['action'] ? 'already here: link' : $p['action'];
				$hold   = $p['held'] || ! empty( $p['not_by'] ) ? ' (held)' : '';
				return array( 'key' => $p['key'], 'action' => $action . $hold, 'item' => $p['label'], 'by' => isset( $p['by'] ) ? $p['by'] : '' );
			}, array_values( $state['preview'] ) ), array( 'key', 'action', 'item', 'by' ) );
		}
		if ( isset( $assoc['by'] ) && empty( $state['by_hit'] ) ) {
			$seen = ! empty( $state['by_seen'] ) ? implode( ', ', array_keys( $state['by_seen'] ) ) : 'none recorded';
			if ( $state['opts']['dry_run'] ) {
				WP_CLI::warning( sprintf(
					'Nothing on live was changed by "%s", so a pull with --by would hold everything back. People who made changes: %s.',
					$assoc['by'],
					$seen
				) );
			} else {
				WP_CLI::warning( sprintf(
					'Nothing on live was changed by "%s", so nothing was pulled and every change was held back. People who made changes: %s. Pull them later with `wp livepull pull --include-held=all`.',
					$assoc['by'],
					$seen
				) );
			}
		}
		if ( ! empty( $state['report']['held'] ) ) {
			WP_CLI::log( sprintf( 'Held back for later: %d item(s). See `wp livepull held`.', count( $state['report']['held'] ) ) );
		}
	}

	/**
	 * Check the connection to live, and say how to fix anything that's wrong.
	 */
	public function doctor( $args, $assoc ) {
		$fails = 0;
		foreach ( LivePull_Health::run() as $c ) {
			$colour = array( 'ok' => '%G✓', 'warn' => '%Y!', 'fail' => '%R✕' );
			WP_CLI::log( WP_CLI::colorize( $colour[ $c['status'] ] . ' ' . $c['title'] . '%n' ) . ( $c['detail'] ? '  (' . $c['detail'] . ')' : '' ) );
			if ( $c['fix'] ) {
				WP_CLI::log( '    How to fix: ' . $c['fix'] );
			}
			$fails += 'fail' === $c['status'] ? 1 : 0;
		}
		$fails ? WP_CLI::error( 'Something needs fixing (see above).' ) : WP_CLI::success( 'All good.' );
	}

	/**
	 * Print the details to include in a bug report (no keys or passwords).
	 */
	public function report( $args, $assoc ) {
		WP_CLI::log( LivePull_Health::diagnostics() );
	}

	/**
	 * Plugins that differ from live, and bring chosen ones in line (installs live's version).
	 *
	 * ## OPTIONS
	 *
	 * [--update=<plugins>]
	 * : Comma-separated plugin files (as listed), or "all". Without it, only lists.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp livepull plugins
	 *     wp livepull plugins --update=all --yes
	 *
	 * @when after_wp_load
	 */
	public function plugins( $args, $assoc ) {
		$rows = LivePull_Plugins::compare();
		if ( is_wp_error( $rows ) ) {
			WP_CLI::error( $rows->get_error_message() );
		}
		if ( ! $rows ) {
			WP_CLI::success( 'Every plugin live has is here at the same version.' );
			return;
		}
		$table = array();
		foreach ( $rows as $r ) {
			$table[] = array(
				'plugin' => $r['file'],
				'name'   => $r['name'],
				'here'   => '' !== $r['here'] ? $r['here'] : 'not installed',
				'live'   => $r['live'] . ( $r['live_active'] ? '' : ' (off)' ),
				'from'   => 'org' === $r['source'] ? 'WordPress.org' : 'live (you approve it on live)',
				'note'   => '' !== $r['blocked'] ? $r['blocked'] : ( $r['newer_here'] ? 'newer here: live\'s would be a downgrade' : '' ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $table, array( 'plugin', 'name', 'here', 'live', 'from', 'note' ) );
		if ( empty( $assoc['update'] ) ) {
			return;
		}
		$want = 'all' === $assoc['update'] ? wp_list_pluck( $rows, 'file' ) : array_map( 'trim', explode( ',', (string) $assoc['update'] ) );
		$all  = 'all' === $assoc['update'];
		$pick = array_values( array_filter( $rows, function ( $r ) use ( $want, $all ) {
			// "all" skips downgrades. They have to be named.
			return in_array( $r['file'], $want, true ) && '' === $r['blocked'] && ! ( $all && $r['newer_here'] );
		} ) );
		if ( ! $pick ) {
			WP_CLI::error( 'None of those plugins differ from live.' );
		}
		WP_CLI::confirm(
			sprintf(
				'Install live\'s version of %d plugin(s) here? Plugins not installed here are added; the current versions are backed up first.',
				count( $pick )
			),
			$assoc
		);
		$grant   = '';
		$approve = function () {
			$req = LivePull_Puller::client()->get( 'full-request', array( 'site' => home_url(), 'purpose' => 'plugins' ) );
			if ( is_wp_error( $req ) || empty( $req['id'] ) || empty( $req['approve_url'] ) ) {
				WP_CLI::error( ( is_wp_error( $req ) ? $req->get_error_message() . ' ' : '' ) . 'Couldn\'t ask live for approval (live needs LivePull 1.6.0 or later).' );
			}
			WP_CLI::log( 'Some of these come from live\'s own files. Open this link, log in to live if asked, and click "Approve sending plugin files" (it expires in 15 minutes):' );
			WP_CLI::log( (string) $req['approve_url'] );
			$until = time() + 15 * MINUTE_IN_SECONDS;
			do {
				sleep( 3 );
				$st    = LivePull_Puller::client()->get( 'full-request-status', array( 'id' => (string) $req['id'] ) );
				$state = is_wp_error( $st ) || empty( $st['state'] ) ? 'error' : (string) $st['state'];
			} while ( 'waiting' === $state && time() < $until );
			if ( 'approved' !== $state || empty( $st['grant'] ) ) {
				WP_CLI::error( 'declined' === $state ? 'It was declined on live. Nothing more was changed.' : 'It wasn\'t approved on live in time. Nothing more was changed.' );
			}
			return (string) $st['grant'];
		};
		if ( in_array( 'live', wp_list_pluck( $pick, 'source' ), true ) ) {
			$grant = $approve();
		}
		$failed  = 0;
		$turn_on = array();
		foreach ( $pick as $r ) {
			$res = LivePull_Plugins::update( $r['file'], $grant, false );
			if ( is_wp_error( $res ) && 'livepull_plugin_needs_approval' === $res->get_error_code() && '' === $grant ) {
				$grant = $approve(); // WordPress.org didn't have it after all.
				$res   = LivePull_Plugins::update( $r['file'], $grant, false );
			}
			if ( is_wp_error( $res ) ) {
				WP_CLI::warning( $r['name'] . ': ' . $res->get_error_message() );
				++$failed;
				continue;
			}
			WP_CLI::log( sprintf(
				'%s: %s → %s%s',
				$res['name'],
				'' !== $res['from'] ? $res['from'] : 'not installed',
				$res['to'],
				$res['backup'] ? ' (previous version backed up: ' . $res['backup'] . ')' : ''
			) );
			if ( $res['activate'] ) {
				$turn_on[] = $res['file'];
			}
		}
		foreach ( LivePull_Plugins::activate( $turn_on ) as $f => $ok ) {
			if ( true !== $ok ) {
				WP_CLI::warning( 'Installed but not switched on: ' . $f . ': ' . $ok );
				++$failed;
			}
		}
		if ( $failed ) {
			WP_CLI::error( sprintf( '%d plugin(s) weren\'t fully done (see above).', $failed ) );
		}
		WP_CLI::success( 'The chosen plugins now match live.' );
	}

	/**
	 * Show or change which optional kinds of content this site pulls.
	 *
	 * [--on=<groups>]
	 * : Comma-separated groups to switch on (templates, forms, comments, acf_options).
	 *
	 * [--off=<groups>]
	 * : Comma-separated groups to switch off.
	 *
	 * ## EXAMPLES
	 *
	 *     wp livepull groups
	 *     wp livepull groups --on=comments,forms
	 */
	public function groups( $args, $assoc ) {
		$g = LivePull_Config::groups();
		foreach ( array( 'on' => true, 'off' => false ) as $flag => $val ) {
			if ( isset( $assoc[ $flag ] ) ) {
				foreach ( array_filter( array_map( 'trim', explode( ',', $assoc[ $flag ] ) ) ) as $name ) {
					if ( ! isset( $g[ $name ] ) ) {
						WP_CLI::error( "Unknown group \"$name\". Choose from: " . implode( ', ', array_keys( $g ) ) );
					}
					$g[ $name ] = $val;
				}
			}
		}
		if ( isset( $assoc['on'] ) || isset( $assoc['off'] ) ) {
			LivePull_Config::save_groups( $g );
		}
		$defs = LivePull_Config::optional_groups();
		$rows = array();
		foreach ( LivePull_Config::groups() as $name => $on ) {
			$rows[] = array( 'group' => $name, 'pulled' => $on ? 'yes' : 'no', 'what' => $defs[ $name ]['label'] );
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'group', 'pulled', 'what' ) );
	}

	/**
	 * Show or change scheduled pulls.
	 *
	 * [--every=<frequency>]
	 * : off, hourly, twicedaily, daily or weekly.
	 *
	 * [--email=<yes|no>]
	 * : Email a summary when something came across or needs a decision.
	 *
	 * [--run-now]
	 * : Run a scheduled pull now (as the scheduler would).
	 *
	 * ## EXAMPLES
	 *
	 *     wp livepull schedule --every=daily
	 *     wp livepull schedule --every=off
	 */
	public function schedule( $args, $assoc ) {
		$s = LivePull_Schedule::settings();
		if ( isset( $assoc['every'] ) || isset( $assoc['email'] ) ) {
			$s = LivePull_Schedule::save(
				isset( $assoc['every'] ) ? $assoc['every'] : $s['every'],
				isset( $assoc['email'] ) ? 'yes' === $assoc['email'] : $s['email']
			);
		}
		if ( \WP_CLI\Utils\get_flag_value( $assoc, 'run-now' ) ) {
			$r = LivePull_Schedule::run();
			$s = LivePull_Schedule::settings();
			if ( is_wp_error( $r ) ) {
				WP_CLI::warning( 'Scheduled pull didn\'t run: ' . $r->get_error_message() );
			} else {
				WP_CLI::log( 'Scheduled pull ran: ' . $s['last_result'] );
			}
		}
		$next = LivePull_Schedule::next();
		WP_CLI::log( 'Scheduled pulls: ' . LivePull_Schedule::choices()[ $s['every'] ] . ( $s['email'] ? ', with email summaries' : '' ) );
		WP_CLI::log( 'Next run: ' . ( $next ? wp_date( 'Y-m-d H:i', $next ) : '-' ) );
		WP_CLI::log( 'Last run: ' . ( $s['last_run'] ? wp_date( 'Y-m-d H:i', $s['last_run'] ) . ' – ' . $s['last_result'] : '-' ) );
	}

	/**
	 * Anonymous usage stats: switch them on or off, or see what would be sent.
	 *
	 * Off by default. While on, once a week this site sends a random site ID and a few version
	 * numbers to LivePull's author. Never the site address, emails, content or settings.
	 *
	 * ## OPTIONS
	 *
	 * [<on|off|status>]
	 * : on: share, off: stop and send nothing more, status (default): show the choice and the exact message.
	 *
	 * ## EXAMPLES
	 *
	 *     wp livepull stats
	 *     wp livepull stats on
	 *     wp livepull stats off
	 */
	public function stats( $args, $assoc ) {
		$what = isset( $args[0] ) ? strtolower( $args[0] ) : 'status';
		if ( ! in_array( $what, array( 'on', 'off', 'status' ), true ) ) {
			WP_CLI::error( 'Use "on", "off" or "status".' );
		}
		if ( 'on' === $what && LivePull_Stats::forced_off() ) {
			WP_CLI::error( 'LIVEPULL_DISABLE_STATS is set in wp-config.php, so stats stay off.' );
		}
		if ( 'status' !== $what ) {
			LivePull_Stats::set( 'on' === $what );
		}
		if ( LivePull_Stats::forced_off() ) {
			WP_CLI::log( 'Usage stats: off (LIVEPULL_DISABLE_STATS in wp-config.php).' );
			return;
		}
		if ( ! LivePull_Stats::enabled() ) {
			WP_CLI::log( 'Usage stats: off. Nothing is sent.' );
			return;
		}
		$next = wp_next_scheduled( LivePull_Stats::HOOK );
		WP_CLI::log( 'Usage stats: on, once a week to ' . ( LivePull_Stats::endpoint() ? LivePull_Stats::endpoint() : '(no valid https address, so nothing is sent)' ) );
		WP_CLI::log( 'Next: ' . ( $next ? wp_date( 'Y-m-d H:i', $next ) : '-' ) . '. Last: ' . ( LivePull_Stats::last_sent() ? wp_date( 'Y-m-d H:i', LivePull_Stats::last_sent() ) : '-' ) );
		WP_CLI::log( 'The message: ' . wp_json_encode( LivePull_Stats::payload() ) );
	}

	/**
	 * List items held back from earlier pulls, or forget them.
	 *
	 * [--forget=<keys>]
	 * : Comma-separated keys to remove from the list without pulling them, or "all".
	 *
	 * ## EXAMPLES
	 *
	 *     wp livepull held
	 *     wp livepull pull --include-held=all
	 */
	public function held( $args, $assoc ) {
		if ( isset( $assoc['forget'] ) ) {
			$keys = 'all' === $assoc['forget'] ? array_keys( LivePull_Puller::held() ) : array_map( 'trim', explode( ',', $assoc['forget'] ) );
			LivePull_Puller::forget_held( $keys );
			WP_CLI::success( 'Forgotten.' );
			return;
		}
		$held = LivePull_Puller::held();
		if ( ! $held ) {
			WP_CLI::success( 'Nothing is held back.' );
			return;
		}
		$rows = array();
		foreach ( $held as $key => $h ) {
			$rows[] = array( 'key' => $key, 'item' => $h['label'], 'held since' => gmdate( 'Y-m-d H:i', (int) $h['time'] ) );
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'item', 'held since' ) );
	}

	/**
	 * Show recent pulls, copies and restores on this site.
	 *
	 * [--details]
	 * : List the items in each entry.
	 */
	public function history( $args, $assoc ) {
		$all = LivePull_History::all();
		if ( ! $all ) {
			WP_CLI::success( 'No history yet.' );
			return;
		}
		foreach ( $all as $e ) {
			WP_CLI::log( sprintf(
				'%s  %-7s %-9s %s%s',
				wp_date( 'Y-m-d H:i', $e['time'] ),
				$e['kind'],
				$e['source'],
				LivePull_History::summary( $e ),
				$e['note'] ? ' (' . $e['note'] . ')' : ''
			) );
			if ( \WP_CLI\Utils\get_flag_value( $assoc, 'details' ) ) {
				foreach ( array( 'created', 'updated', 'deleted', 'conflicts', 'held', 'skipped', 'errors' ) as $k ) {
					foreach ( $e[ $k ] as $line ) {
						WP_CLI::log( '      ' . $k . ': ' . $line );
					}
				}
			}
		}
	}

	/**
	 * List items changed on live AND locally, which pulls left alone.
	 */
	public function conflicts( $args, $assoc ) {
		$conflicts = LivePull_Puller::conflicts();
		if ( ! $conflicts ) {
			WP_CLI::success( 'No unresolved conflicts.' );
			return;
		}
		$rows = array();
		foreach ( $conflicts as $key => $c ) {
			$term   = 0 === strpos( $key, 'term:' );
			$ref    = $c['local_id'] ? $c['local_id'] : substr( $key, strpos( $key, ':' ) + 1 );
			$rows[] = array(
				'item'              => LivePull_Importer::display_label( $key, $c['local_id'], $c['label'] ),
				'reason'            => str_replace( 'AND changed locally', 'and on this site', $c['reason'] ),
				'on live'           => LivePull_Puller::who_when( $c ),
				'take live version' => 'wp livepull take ' . $ref . ( $term ? ' --term' : '' ),
				'keep yours'        => 'wp livepull keep ' . $ref . ( $term ? ' --term' : '' ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'item', 'reason', 'on live', 'take live version', 'keep yours' ) );
	}

	/**
	 * Overwrite one local item with live's current version.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Local post/term ID, or a 32-character sync ID.
	 *
	 * [--term]
	 * : The ID is a term, not a post.
	 */
	public function take( $args, $assoc ) {
		$key = LivePull_Puller::key_from( $args[0], \WP_CLI\Utils\get_flag_value( $assoc, 'term', false ) ? 'term' : 'post' );
		if ( is_wp_error( $key ) ) {
			WP_CLI::error( $key->get_error_message() );
		}
		$report = LivePull_Puller::take( $key );
		if ( is_wp_error( $report ) ) {
			WP_CLI::error( $report->get_error_message() );
		}
		$this->print_report( $report, false );
	}

	/**
	 * Keep your local version of a conflicted item and dismiss the conflict.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Local post/term ID, or a 32-character sync ID.
	 *
	 * [--term]
	 * : The ID is a term, not a post.
	 */
	public function keep( $args, $assoc ) {
		$key = LivePull_Puller::key_from( $args[0], \WP_CLI\Utils\get_flag_value( $assoc, 'term', false ) ? 'term' : 'post' );
		if ( is_wp_error( $key ) ) {
			WP_CLI::error( $key->get_error_message() );
		}
		LivePull_Puller::keep( $key );
		WP_CLI::success( 'Keeping your local version. If live edits it again you will be warned again.' );
	}

	/**
	 * List content changed on this site since it was last pulled from live.
	 *
	 * @subcommand local-changes
	 */
	public function local_changes( $args, $assoc ) {
		$rows = LivePull_Puller::local_changes();
		if ( ! $rows ) {
			WP_CLI::success( 'Nothing changed locally since the last pull.' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'item', 'action' ) );
	}

	/**
	 * Replace this site's whole database (and optionally uploads) with a copy of live.
	 *
	 * Backs up first. Keeps this site's URL, LivePull connection and search-engine setting.
	 *
	 * ## OPTIONS
	 *
	 * [--skip-files]
	 * : Don't copy live's uploads folder.
	 *
	 * [--discard-local]
	 * : Don't keep your local content changes since the last pull (by default pages, posts,
	 * media, menus, categories and comments you changed are put back after the copy, and
	 * anything live also changed is listed as a conflict). Settings always come from live.
	 *
	 * [--grant=<code>]
	 * : One-hour grant code from `wp livepull copy-allow` on live (or LivePull → Copy everything
	 * from this site → Allow for 1 hour). You can also save it first with
	 * `wp option update livepull_full_copy_grant <code>`.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * @subcommand clone
	 */
	public function clone_( $args, $assoc ) {
		if ( ! empty( $assoc['grant'] ) ) {
			update_option( 'livepull_full_copy_grant', preg_replace( '/\s+/', '', (string) $assoc['grant'] ), false );
		}
		if ( empty( $assoc['grant'] ) && '' === (string) get_option( 'livepull_full_copy_grant', '' ) ) {
			// No code: fine only if live allows copies anyway (LIVEPULL_ALLOW_FULL_COPY on live).
			$notices = array();
			$remote  = LivePull_Puller::connect( $notices, true );
			if ( is_wp_error( $remote ) ) {
				WP_CLI::error( $remote->get_error_message() );
			}
			if ( empty( $remote['full_copy'] ) ) {
				WP_CLI::error( 'Copy everything needs a grant code from live. On live, run `wp livepull copy-allow` (or open LivePull and click "Allow for 1 hour" under "Copy everything from this site"), then run this again with --grant=<code>.' );
			}
		}
		$discard = (bool) \WP_CLI\Utils\get_flag_value( $assoc, 'discard-local', false );
		WP_CLI::confirm(
			$discard
				? "Replace this site's WHOLE database with a copy of live, discarding your local changes? (It's backed up first.)"
				: "Replace this site's database with a copy of live, keeping your local changes since the last pull? (It's backed up first.)",
			$assoc
		);
		$state = LivePull_Full::start( array(
			'files'      => ! \WP_CLI\Utils\get_flag_value( $assoc, 'skip-files', false ),
			'keep_local' => ! $discard,
		) );
		if ( is_wp_error( $state ) ) {
			WP_CLI::error( $state->get_error_message() );
		}
		$last = '';
		do {
			$state = LivePull_Full::step( $state, 3 );
			if ( is_wp_error( $state ) ) {
				WP_CLI::error( $state->get_error_message() . ' Nothing on this site was changed.' );
			}
			$line = $state['activity'] . ' · ' . $state['rows_done'] . ' rows' . ( $state['files_got'] ? ' · ' . $state['files_got'] . ' files' : '' );
			if ( $line !== $last ) {
				WP_CLI::log( $line );
				$last = $line;
			}
		} while ( ! $state['done'] );
		foreach ( $state['errors'] as $e ) {
			WP_CLI::warning( $e );
		}
		if ( $state['backup_file'] ) {
			WP_CLI::log( 'Previous database backed up to ' . basename( $state['backup_file'] ) );
		}
		if ( ! empty( $state['kept_back'] ) ) {
			WP_CLI::log( sprintf(
				'Kept %d of your local changes.%s',
				$state['kept_back'],
				$state['kept_conflicts']
					? sprintf( ' %d were also changed on live: see `wp livepull conflicts`.', $state['kept_conflicts'] )
					: ''
			) );
		}
		WP_CLI::success( sprintf(
			'This site is now a copy of live: %d tables, %d rows, %d files downloaded. Log in with your live username and password.',
			count( $state['tables'] ),
			$state['rows_done'],
			$state['files_got']
		) );
	}

	/**
	 * On live: allow one Copy everything for the next hour and print the grant code.
	 *
	 * @param array $args  Unused.
	 * @param array $assoc Unused.
	 *
	 * @subcommand copy-allow
	 */
	public function copy_allow( $args, $assoc ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.

		if ( ! current_user_can( 'manage_options' ) ) {
			WP_CLI::error( 'Run this as an administrator: add --user=<admin>.' );
		}
		$token = LivePull_Full::grant();
		WP_CLI::log( $token );
		WP_CLI::success( 'Copy everything is allowed for 1 hour, once. Paste this grant code on the local site, or pass --grant to `wp livepull clone`.' );
	}

	/**
	 * Undo a pull: restore a backup taken before it.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : Backup file name (see `wp livepull backups`). Defaults to the most recent.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 */
	public function restore( $args, $assoc ) {
		$all = LivePull_Backup::all();
		if ( ! $all ) {
			WP_CLI::error( 'No backups found in ' . LivePull_Backup::dir() . '.' );
		}
		$file = isset( $args[0] ) ? LivePull_Backup::find( $args[0] ) : $all[0]['file'];
		if ( ! $file ) {
			WP_CLI::error( 'Backup not found. Run `wp livepull backups` to list them.' );
		}
		WP_CLI::confirm( 'Restore ' . basename( $file ) . '? Everything pulled or edited since then will be undone.', $assoc );
		$lock = LivePull_Puller::lock_acquire( 'restore' );
		if ( '' === $lock ) {
			WP_CLI::error( 'A pull or copy is running. Wait for it to finish, then try again.' );
		}
		$now = LivePull_Backup::create( 0 === strpos( basename( $file ), 'pre-copy-' ), $file );
		if ( is_wp_error( $now ) ) {
			LivePull_Puller::lock_release( $lock );
			WP_CLI::error( 'Could not back up the current state first, so nothing was restored: ' . $now->get_error_message() );
		}
		WP_CLI::log( 'Current state backed up first: ' . basename( $now ) );
		$res = LivePull_Backup::restore( $file ); // Clears the lock when it finishes.
		if ( is_wp_error( $res ) ) {
			LivePull_Puller::lock_release( $lock );
			WP_CLI::error( $res->get_error_message() );
		}
		WP_CLI::success( 'Restored ' . basename( $file ) . '.' );
	}

	/**
	 * List backups taken before pulls.
	 */
	public function backups( $args, $assoc ) {
		$rows = array();
		foreach ( LivePull_Backup::all() as $b ) {
			$rows[] = array( 'file' => $b['name'], 'taken' => wp_date( 'Y-m-d H:i:s', $b['time'] ), 'size' => size_format( $b['size'] ) );
		}
		$rows ? \WP_CLI\Utils\format_items( 'table', $rows, array( 'file', 'taken', 'size' ) ) : WP_CLI::log( 'No backups yet.' );
	}

	/**
	 * Show this site's key, for connecting a local copy to it.
	 *
	 * @subcommand key
	 */
	public function key_( $args, $assoc ) {
		$secret = LivePull_Config::secret();
		if ( strlen( $secret ) < 32 ) {
			if ( defined( 'LIVEPULL_SECRET' ) ) {
				WP_CLI::error( 'LIVEPULL_SECRET in wp-config.php is shorter than 32 characters.' );
			}
			$secret = bin2hex( random_bytes( 32 ) );
			update_option( 'livepull_secret', $secret, false );
			WP_CLI::log( 'Generated a new key.' );
		}
		WP_CLI::log( 'URL: ' . home_url() );
		WP_CLI::log( 'Key: ' . $secret );
		require_once __DIR__ . '/class-admin.php';
		WP_CLI::log( 'On your local site run:  wp livepull connect ' . LivePull_Admin::make_code() );
	}

	/**
	 * Delete old log rows. Mainly useful on live.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Keep this many days of history.
	 * ---
	 * default: 180
	 * ---
	 */
	public function prune( $args, $assoc ) {
		global $wpdb;
		$days = max( 1, (int) $assoc['days'] );
		$n    = $wpdb->query( $wpdb->prepare(
			'DELETE FROM %i WHERE created_at < %s',
			LivePull_Config::table(),
			gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
		) );
		WP_CLI::success( "Deleted {$n} log rows older than {$days} days." );
	}

	private function print_report( array $r, $dry ) {
		foreach ( array( 'created' => 'create', 'updated' => 'update', 'deleted' => 'delete' ) as $k => $label ) {
			if ( $r[ $k ] ) {
				WP_CLI::log( '' );
				WP_CLI::log( WP_CLI::colorize( '%G' . ( $dry ? 'Would ' . $label : ucfirst( $k ) ) . ' (' . count( $r[ $k ] ) . ')%n' ) );
				foreach ( $r[ $k ] as $line ) {
					WP_CLI::log( '  ' . $line );
				}
			}
		}
		if ( $r['conflicts'] ) {
			WP_CLI::log( '' );
			WP_CLI::log( WP_CLI::colorize( '%YConflicts – left as they are locally (' . count( $r['conflicts'] ) . ')%n' ) );
			foreach ( $r['conflicts'] as $c ) {
				WP_CLI::log( '  ' . $c['label'] . ' – ' . $c['reason'] );
			}
			WP_CLI::log( '  Resolve with: wp livepull conflicts' );
		}
		foreach ( array( 'skipped' => '%Y', 'errors' => '%R' ) as $k => $colour ) {
			if ( $r[ $k ] ) {
				WP_CLI::log( '' );
				WP_CLI::log( WP_CLI::colorize( $colour . ucfirst( $k ) . ' (' . count( $r[ $k ] ) . ')%n' ) );
				foreach ( $r[ $k ] as $line ) {
					WP_CLI::log( '  ' . $line );
				}
			}
		}
		WP_CLI::log( '' );
		$summary = sprintf(
			'%s%d created, %d updated, %d deleted, %d conflicts, %d media files downloaded.',
			$dry ? 'Dry run: ' : '',
			count( $r['created'] ),
			count( $r['updated'] ),
			count( $r['deleted'] ),
			count( $r['conflicts'] ),
			$r['files']
		);
		$r['errors'] ? WP_CLI::warning( $summary ) : WP_CLI::success( $summary );
	}

	/* ================================================================ Push */

	/**
	 * On live: allow pushes from staging and print the push code to paste there. Makes a new
	 * push key each time (older codes stop working).
	 *
	 * ## OPTIONS
	 *
	 * [--expires=<when>]
	 * : When pushes switch themselves off.
	 * ---
	 * default: 1h
	 * options:
	 *   - 1h
	 *   - 1d
	 *   - 7d
	 * ---
	 *
	 * [--scripts]
	 * : Allow scripts and unfiltered HTML in the next push. Off unless you pass this.
	 *
	 * @subcommand push-allow
	 */
	public function push_allow( $args, $assoc ) {
		$ttl  = array(
			'1h' => HOUR_IN_SECONDS,
			'1d' => DAY_IN_SECONDS,
			'7d' => 7 * DAY_IN_SECONDS,
		);
		$when = isset( $assoc['expires'] ) ? $assoc['expires'] : '1h';
		if ( ! isset( $ttl[ $when ] ) ) {
			WP_CLI::error( 'Use --expires=1h, 1d or 7d.' );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			WP_CLI::error( 'Run this as an administrator: add --user=<admin>. Pushes are written with that administrator\'s permissions.' );
		}
		$code = LivePull_Push::enable( $ttl[ $when ], (bool) \WP_CLI\Utils\get_flag_value( $assoc, 'scripts', false ) );
		if ( is_wp_error( $code ) ) {
			WP_CLI::error( $code->get_error_message() );
		}
		WP_CLI::log( $code );
		WP_CLI::success( 'Pushes allowed for ' . $when . '. Paste the code above on staging with `wp livepull push-connect <code>`.' );
	}

	/**
	 * On live: stop accepting pushes (the push key stops working at once).
	 *
	 * @subcommand push-off
	 */
	public function push_off( $args, $assoc ) {
		LivePull_Push::disable();
		WP_CLI::success( 'Pushes switched off.' );
	}

	/**
	 * On live: recent pushes received.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand pushes
	 */
	public function pushes( $args, $assoc ) {
		$rows = array();
		foreach ( LivePull_Push::records() as $r ) {
			$rows[] = array(
				'id'      => $r['id'],
				'when'    => wp_date( 'Y-m-d H:i', (int) $r['time'] ),
				'from'    => $r['from'],
				'status'  => $r['status'],
				'summary' => 'done' === $r['status'] || 'undone' === $r['status']
					? LivePull_History::summary( self::summary_counts( $r['report'] ) )
					: ( isset( $r['error'] ) ? $r['error'] : '' ),
			);
		}
		if ( ! $rows ) {
			WP_CLI::log( 'No pushes yet.' );
			return;
		}
		if ( isset( $assoc['format'] ) && 'ids' === $assoc['format'] ) {
			WP_CLI::log( implode( ' ', wp_list_pluck( $rows, 'id' ) ) );
			return;
		}
		\WP_CLI\Utils\format_items(
			isset( $assoc['format'] ) ? $assoc['format'] : 'table',
			$rows,
			array( 'id', 'when', 'from', 'status', 'summary' )
		);
	}

	private static function summary_counts( array $r ) {
		$e = array();
		foreach ( array( 'created', 'updated', 'deleted' ) as $k ) {
			$e[ $k . '_count' ] = isset( $r[ $k ] ) ? count( (array) $r[ $k ] ) : 0;
		}
		$e['files'] = isset( $r['files'] ) ? (int) $r['files'] : 0;
		return $e;
	}

	/**
	 * On live: undo a push, putting everything it changed back exactly as it was and removing
	 * what it added.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The push, from `wp livepull pushes`.
	 *
	 * [--force]
	 * : Undo even if the client changed some of those items on live since (their changes are lost).
	 *
	 * @subcommand push-undo
	 */
	public function push_undo( $args, $assoc ) {
		$r = LivePull_Push::undo( $args[0], ! empty( $assoc['force'] ) );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() . ( 'livepull_push_undo_changed' === $r->get_error_code() ? ' Add --force to undo anyway.' : '' ) );
		}
		WP_CLI::success( 'Push undone: live is back as it was before it.' );
	}

	/**
	 * On staging: save the push code from live.
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : From `wp livepull push-allow` or LivePull on live.
	 *
	 * @subcommand push-connect
	 */
	public function push_connect( $args, $assoc ) {
		$r = LivePull_Pusher::connect( $args[0] );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		WP_CLI::success( 'Push code saved. See what would go up with `wp livepull push --dry-run`.' );
	}

	/**
	 * On staging: push changes made here up to live.
	 *
	 * ## OPTIONS
	 *
	 * [<key>...]
	 * : Items to push, as shown by --dry-run (e.g. post:0123…). Leave out with --all.
	 *
	 * [--all]
	 * : Everything changed here, except deletions and items also changed on live.
	 *
	 * [--deletions]
	 * : With --all, also push deletions (pages go to live's Bin).
	 *
	 * [--force=<keys>]
	 * : Comma-separated items changed on live too, to push anyway (live's version is replaced; undo brings it back).
	 *
	 * [--dry-run]
	 * : Only list what changed here and what live says about each item.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 */
	public function push( $args, $assoc ) {
		$plan = LivePull_Pusher::plan();
		if ( is_wp_error( $plan ) ) {
			WP_CLI::error( $plan->get_error_message() );
		}
		if ( ! empty( $assoc['dry-run'] ) ) {
			if ( ! $plan['items'] ) {
				WP_CLI::log( 'Nothing changed here since the last pull.' );
			} else {
				\WP_CLI\Utils\format_items( 'table', array_map( function ( $r ) {
					return array(
						'key'    => $r['key'],
						'item'   => $r['label'],
						'action' => $r['action'],
						'live'   => $r['blocked']
							? 'not pushed: ' . $r['blocked']
							: ( $r['conflict'] ? 'CHANGED ON LIVE TOO' : 'ok' ),
					);
				}, $plan['items'] ), array( 'key', 'item', 'action', 'live' ) );
			}
			if ( $plan['skipped'] ) {
				WP_CLI::log( 'Not pushed (settings and comments stay on each site): ' . implode( ', ', $plan['skipped'] ) );
			}
			return;
		}
		$force = isset( $assoc['force'] ) ? array_filter( array_map( 'trim', explode( ',', (string) $assoc['force'] ) ) ) : array();
		if ( ! empty( $assoc['all'] ) ) {
			$keys = array();
			foreach ( $plan['items'] as $r ) {
				if ( $r['blocked']
					|| ( 'delete' === $r['action'] && empty( $assoc['deletions'] ) )
					|| ( $r['conflict'] && ! in_array( $r['key'], $force, true ) ) ) {
					continue;
				}
				$keys[] = $r['key'];
			}
		} else {
			$keys = $args;
		}
		if ( ! $keys ) {
			WP_CLI::error( 'Nothing to push. Use --dry-run to see what changed, then list items or use --all.' );
		}
		foreach ( $plan['items'] as $r ) {
			if ( in_array( $r['key'], $keys, true ) && $r['conflict'] && ! in_array( $r['key'], $force, true ) ) {
				WP_CLI::error( sprintf(
					'%s was changed on live too. Pull first, or add --force=%s to replace live\'s version.',
					$r['label'],
					$r['key']
				) );
			}
		}
		WP_CLI::confirm( sprintf( 'Push %d item(s) to live? Live backs them up first, and the push can be undone there.', count( $keys ) ), $assoc );
		$state = LivePull_Pusher::start( $keys, $force, 'cli' );
		if ( is_wp_error( $state ) ) {
			$c = $state->get_error_data();
			WP_CLI::error( $state->get_error_message() . ( isset( $c['conflicts'] ) ? ' (' . implode( ', ', (array) $c['conflicts'] ) . ')' : '' ) );
		}
		$state = LivePull_Pusher::step( $state, 0 );
		if ( is_wp_error( $state ) ) {
			WP_CLI::error( $state->get_error_message() );
		}
		$r = $state['report'];
		foreach ( array(
			'created' => 'New on live',
			'updated' => 'Updated on live',
			'deleted' => 'Removed on live',
			'skipped' => 'Notes',
		) as $k => $title ) {
			if ( ! empty( $r[ $k ] ) ) {
				WP_CLI::log( $title . ': ' . implode( '; ', array_slice( (array) $r[ $k ], 0, 20 ) ) . ( count( (array) $r[ $k ] ) > 20 ? '; …' : '' ) );
			}
		}
		WP_CLI::success( sprintf(
			'Pushed (push %s). To undo it, use LivePull on live, or `wp livepull push-undo %s` there.',
			$state['id'],
			$state['id']
		) );
	}
}
