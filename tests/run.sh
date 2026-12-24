#!/usr/bin/env bash
# LivePull end-to-end test suite.
#
# Builds two real WordPress sites ("live" and "local", with different table prefixes and
# different IDs), installs LivePull and popular plugins/page builders on both, then for each
# scenario in tests/scenarios: creates content on live → pulls → checks it on local
# → changes it on live → pulls → checks again. Finally runs "Copy everything" and checks
# the copied site renders.
#
# Requirements: PHP 7.4+, MySQL/MariaDB, WP-CLI (`wp`), zip/unzip.
# Env:
#   LIVEPULL_TEST_DIR      work dir (default /tmp/livepull-test)
#   LIVEPULL_TEST_PLUGINS  folder of plugin zips to install (default /tmp/plugins)
#   LIVEPULL_TEST_CORE     an unpacked WordPress core to copy (default: wp core download)
#   LIVEPULL_TEST_THEME    a theme zip to install and activate on both sites (e.g. Divi.zip)
#   DB_USER / DB_PASS / DB_HOST  (default root / "" / 127.0.0.1)
# Usage: tests/run.sh [scenario-name ...]     e.g. tests/run.sh elementor divi
set -uo pipefail
export WP_CLI_ALLOW_ROOT=1

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WORK="${LIVEPULL_TEST_DIR:-/tmp/livepull-test}"
PLUGINS="${LIVEPULL_TEST_PLUGINS:-/tmp/plugins}"
DB_USER="${DB_USER:-root}"; DB_PASS="${DB_PASS:-}"; DB_HOST="${DB_HOST:-127.0.0.1}"
LIVE_PORT=8101; LOCAL_PORT=8102
LIVE="$WORK/live"; LOCAL="$WORK/local"; STATE="$WORK/state"
W_LIVE="wp --path=$LIVE --quiet"; W_LOCAL="wp --path=$LOCAL --quiet --user=1"
export LIVEPULL_TEST_STATE="$STATE" LIVEPULL_TEST_LIB="$ROOT/tests/lib.php"

say() { printf '\n\033[1m== %s\033[0m\n' "$*"; }
mysql_q() { mysql -u"$DB_USER" ${DB_PASS:+-p"$DB_PASS"} -h"$DB_HOST" -e "$1"; }

setup_site() { # dir db prefix port title
	local dir=$1 db=$2 prefix=$3 port=$4 title=$5
	mysql_q "DROP DATABASE IF EXISTS $db; CREATE DATABASE $db;"
	rm -rf "$dir"
	if [ -n "${LIVEPULL_TEST_CORE:-}" ]; then cp -r "$LIVEPULL_TEST_CORE" "$dir"; else wp core download --path="$dir" --quiet; fi
	wp config create --path="$dir" --dbname="$db" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --dbprefix="$prefix" --quiet --skip-check
	wp core install --path="$dir" --url="http://localhost:$port" --title="$title" --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email --quiet
	wp rewrite structure '/%postname%/' --path="$dir" --quiet
	for z in "$PLUGINS"/*.zip; do [ -e "$z" ] && unzip -qo "$z" -d "$dir/wp-content/plugins/"; done
	mkdir -p "$dir/wp-content/plugins/livepull"
	cp -r "$ROOT/livepull.php" "$ROOT/includes" "$ROOT/assets" "$ROOT/uninstall.php" "$dir/wp-content/plugins/livepull/"
	# Classic menu locations for the menu scenario.
	mkdir -p "$dir/wp-content/mu-plugins"
	echo "<?php add_action( 'after_setup_theme', function () { register_nav_menus( array( 'primary' => 'Primary' ) ); } );" > "$dir/wp-content/mu-plugins/test-menus.php"
	# The tests switch usage stats on: make sure none of it ever reaches the real stats address.
	cat > "$dir/wp-content/mu-plugins/test-no-stats.php" <<'PHP'
<?php add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	return false === $pre && false !== strpos( (string) $url, 'alexmwebdesign.co.uk/wp-json/livepull-stats' ) ? new WP_Error( 'livepull_test_blocked', 'Tests never send real usage stats.' ) : $pre;
}, 99, 3 );
PHP
	cat > "$dir/wp-content/mu-plugins/test-acf.php" <<'PHP'
<?php add_action( 'acf/init', function () {
	acf_add_local_field_group( array( 'key' => 'group_t', 'title' => 'Test', 'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ), 'fields' => array(
		array( 'key' => 'field_t_hero', 'name' => 'hero', 'label' => 'Hero', 'type' => 'image', 'return_format' => 'id' ),
		array( 'key' => 'field_t_related', 'name' => 'related', 'label' => 'Related', 'type' => 'relationship' ),
		array( 'key' => 'field_t_topics', 'name' => 'topics', 'label' => 'Topics', 'type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'multi_select' ),
	) ) );
	acf_add_local_field_group( array( 'key' => 'group_t_opt', 'title' => 'Site options', 'location' => array( array( array( 'param' => 'options_page', 'operator' => '==', 'value' => 'site-options' ) ) ), 'fields' => array(
		array( 'key' => 'field_t_opt_page', 'name' => 'footer_page', 'label' => 'Footer page', 'type' => 'post_object' ),
		array( 'key' => 'field_t_opt_phone', 'name' => 'phone', 'label' => 'Phone', 'type' => 'text' ),
	) ) );
} );
PHP
	for pl in $(wp plugin list --path="$dir" --status=inactive --field=name 2>/dev/null); do
		[ "$pl" = "hello" ] || [ "$pl" = "akismet" ] && continue
		wp plugin activate "$pl" --path="$dir" --quiet 2>&1 | sed "s#^#  [setup $title] #" || true
	done
	if [ -n "${LIVEPULL_TEST_THEME:-}" ]; then
		unzip -qo "$LIVEPULL_TEST_THEME" -d "$dir/wp-content/themes/"
		local th; th=$(unzip -Z1 "$LIVEPULL_TEST_THEME" | head -1 | cut -d/ -f1)
		wp theme activate "$th" --path="$dir" --quiet 2>&1 | sed "s#^#  [setup $title] #" || true
	fi
	wp plugin is-active livepull --path="$dir" || { echo "LivePull failed to activate on $title"; exit 1; }
	# Builders that ship their own "getting started" redirects/notices: keep them quiet.
	wp option update elementor_onboarded 1 --path="$dir" --quiet 2>/dev/null || true
	(cd "$dir" && nohup php -S "localhost:$port" > "$WORK/$port.log" 2>&1 &)
}

stop_servers() { pkill -f "php -S localhost:$LIVE_PORT" 2>/dev/null; pkill -f "php -S localhost:$LOCAL_PORT" 2>/dev/null; true; }

scenarios=()
if [ $# -gt 0 ]; then for s in "$@"; do [ "$s" = "push" ] || scenarios+=("$ROOT/tests/scenarios/$s.php"); done
else for s in "$ROOT"/tests/scenarios/*.php; do scenarios+=("$s"); done; fi

mkdir -p "$WORK"; rm -rf "$STATE"; mkdir -p "$STATE"
stop_servers
say "Setting up live (wp_) and local (loc_) sites"
mysql_q "SELECT 1" >/dev/null || { echo "Can't connect to MySQL as $DB_USER@$DB_HOST (set DB_USER / DB_PASS / DB_HOST)."; exit 1; }
setup_site "$LIVE" livepull_live wp_ $LIVE_PORT "Live site"
setup_site "$LOCAL" livepull_local loc_ $LOCAL_PORT "Local site"
sleep 1

say "Connecting local to live, then making local a full copy"
CODE=$(wp --path="$LIVE" livepull key | grep -o 'livepull1:[A-Za-z0-9+/=]*')
GRANT=$(wp --path="$LIVE" livepull copy-allow --user=admin | head -1)
$W_LOCAL livepull connect "$CODE" >/dev/null
# Live runs a plugin this site doesn't have, and runs LivePull from a differently named folder.
LIVE_ACTIVE=$(wp --path="$LIVE" option get active_plugins --format=json)
cp -r "$LIVE/wp-content/plugins/livepull" "$LIVE/wp-content/plugins/WP-Sync-Tool-main"
wp --path="$LIVE" eval '$a = array_values( array_diff( (array) get_option( "active_plugins" ), array( "livepull/livepull.php" ) ) ); $a[] = "WP-Sync-Tool-main/livepull.php"; $a[] = "not-installed-here/not-installed-here.php"; update_option( "active_plugins", $a );'
out=$(wp --path="$LOCAL" livepull clone --yes --skip-files --grant="$GRANT" 2>&1); echo "$out" | tail -1
wp --path="$LIVE" option update active_plugins "$LIVE_ACTIVE" --format=json >/dev/null
rm -rf "$LIVE/wp-content/plugins/WP-Sync-Tool-main"
LOCAL_ACTIVE=$(wp --path="$LOCAL" option get active_plugins --format=json | sed 's#\\/#/#g')
OTHER=$(echo "$LIVE_ACTIVE" | sed 's#\\/#/#g' | grep -o '"[^"]*"' | tr -d '"' | grep -v '^livepull/' | head -1) # one of live's own plugins (installed on both sites)
if ! echo "$out" | grep -q "^Success:"; then r="  [copy] FAIL: Copy everything didn't finish: $(echo "$out" | tail -2)"
else case "$LOCAL_ACTIVE" in *not-installed-here*|*WP-Sync-Tool-main*) r="  [copy] FAIL: after Copy everything, plugins not installed here are still listed as active: $LOCAL_ACTIVE";; *'"livepull/livepull.php"'*) case "$LOCAL_ACTIVE" in *"\"$OTHER\""*) r="  [copy] PASS: after Copy everything, only plugins installed here are active (LivePull and live's other plugins included)";; *) r="  [copy] FAIL: after Copy everything, live's other plugins aren't active here: $LOCAL_ACTIVE";; esac;; *) r="  [copy] FAIL: after Copy everything, LivePull isn't active here: $LOCAL_ACTIVE";; esac
fi
if echo "$out" | grep -q "not-installed-here"; then r2="  [copy] PASS: and it says which of live's plugins aren't installed here"; else r2="  [copy] FAIL: it didn't say which of live's plugins aren't installed here"; fi
printf '%s\n%s\n' "$r" "$r2" | tee "$WORK/out-copy.txt"
$W_LOCAL livepull groups --on=templates,forms,comments,acf_options >/dev/null
# After a copy, local's users are live's: same login (admin/admin).
# Local-only content so new live items get DIFFERENT IDs here.
for i in $(seq 1 25); do $W_LOCAL post create --post_title="Local only $i" --post_status=draft; done
for i in 1 2 3; do $W_LOCAL term create category "Local cat $i"; done

pass=0; fail=0
run_phase() { # site phase
	local site=$1 phase=$2
	for s in "${scenarios[@]}"; do
		out=$(wp --path="$site" eval-file "$s" "$phase" 2>&1)
		[ -n "$out" ] && echo "$out" | sed "s#^#  [$(basename "$s" .php)] #"
	done
}
count() {
	pass=$((pass + $(grep -c '^  \[.*\] PASS' "$1" || true)))
	fail=$((fail + $(grep -c '^  \[.*\] FAIL' "$1" || true)))
	# A scenario that crashed or couldn't run counts as a failure too.
	fail=$((fail + $(grep -c '^  \[.*\] \(Error\|PHP Fatal\|Fatal error\|PHP Warning\)' "$1" || true)))
}
count "$WORK/out-copy.txt"

say "1. Creating content on live"
run_phase "$LIVE" create | tee "$WORK/out-create.txt" | grep -v PASS || true
say "   Pulling"
wp --path="$LOCAL" livepull pull --skip-backup 2>&1 | tail -3
say "   Checking on local"
run_phase "$LOCAL" verify | tee "$WORK/out-verify.txt"; count "$WORK/out-verify.txt"

say "   Waiting count ignores logged settings a pull would skip"
run_phase "$LIVE" log_nonpulled_option
run_phase "$LOCAL" verify_waiting | tee "$WORK/out-waiting.txt"; count "$WORK/out-waiting.txt"

say "2. Changing content on live (edits, deletions, conflicts)"
run_phase "$LOCAL" local_change > /dev/null
run_phase "$LIVE" change | grep -v PASS || true
say "   Checking the preview"
run_phase "$LOCAL" verify_preview | tee "$WORK/out-preview.txt"; count "$WORK/out-preview.txt"
wp --path="$LOCAL" livepull pull --skip-backup 2>&1 | tail -3
say "   Checking on local"
export LIVEPULL_TEST_GRANT=$(wp --path="$LIVE" livepull copy-allow --user=admin | head -1) # extras: Copy everything's uploads list
run_phase "$LOCAL" verify_change | tee "$WORK/out-change.txt"; count "$WORK/out-change.txt"

say "3. Copy everything from live (full copy) and render check"
run_phase "$LIVE" before_copy | grep -v PASS || true
GRANT=$(wp --path="$LIVE" livepull copy-allow --user=admin | head -1)
wp --path="$LOCAL" livepull clone --yes --grant="$GRANT" 2>&1 | tail -2
export LIVEPULL_TEST_GRANT=$(wp --path="$LIVE" livepull copy-allow --user=admin | head -1) # safety: a second, interrupted copy
run_phase "$LOCAL" verify_full | tee "$WORK/out-full.txt"; count "$WORK/out-full.txt"

if [ $# -eq 0 ] || [[ " $* " == *" push "* ]]; then
say "4. Push from local to live"
# Failure injection for the rollback tests (only when the test option is set).
cat > "$LIVE/wp-content/mu-plugins/test-push-fail.php" <<'PHP'
<?php add_action( 'livepull_push_before_chunk', function ( $start ) {
	if ( get_option( 'livepull_test_fail_chunk' ) && $start > 0 ) {
		throw new RuntimeException( 'test failure after the first chunk' );
	}
	// The client edits a pushed post while a later part of the push is running.
	$late = (int) get_option( 'livepull_test_edit_during_late' );
	if ( $late && $start > 0 && 'Client edit mid-push' !== get_the_title( $late ) ) {
		wp_update_post( array( 'ID' => $late, 'post_title' => 'Client edit mid-push' ) );
	}
	// The client edits a pushed post while the push is running.
	$edit = (int) get_option( 'livepull_test_edit_during' );
	if ( $edit && 'Client edit mid-push' !== get_the_title( $edit ) ) {
		wp_update_post( array( 'ID' => $edit, 'post_title' => 'Client edit mid-push' ) );
	}
} );
PHP
PUSH_CODE=$(wp --path="$LIVE" --user=1 livepull push-allow --expires=1d 2>&1 | grep -o 'livepullpush1:[A-Za-z0-9+/=]*')
PT="$ROOT/tests/push.php"
S() { wp --path="$LOCAL" --user=1 eval-file "$PT" "$@" 2>&1 | sed 's#^#  [push] #'; }
P() { wp --path="$LIVE" --user=1 eval-file "$PT" "$@" 2>&1 | sed 's#^#  [push] #'; }
PULL() { wp --path="$LOCAL" --user=1 livepull pull --skip-backup --theirs >/dev/null 2>&1; }
{
	S connect "$PUSH_CODE"
	say "   A. Pushing new and changed content"
	S a_make; S a_push_some; P a_verify_some
	P fp_save before_a
	S a_push_all; P a_verify; P a_match; S a_after
	say "   B. Undo puts live back exactly"
	P undo_latest; P fp_check before_a; S b_staging_again
	S a_push_all; P a_verify; P a_match
	say "   C. Conflicts with the client's edits"
	S c_staging_edit; P c_client_edit; S c_push; P c_verify_kept
	S c_race; P c_race_client; S c_race_push
	P fp_save before_c; S c_force; P c_verify_forced
	P undo_latest; P fp_check before_c; P c_verify_unforced
	S c_force; P undo_refuses_changed
	say "   D. Failures part-way are put back"
	S d_make; P d_arm; P fp_save before_d
	S d_push_fails; P fp_check before_d; P d_verify_failed; P d_disarm
	S d_abandon; P d_stale; P fp_check before_d
	S d_push_ok
	say "   E. Deletions"
	S e_make; P e_client_comment; S e_delete
	P fp_save before_e; S e_push_deletions; P e_verify
	P undo_latest; P fp_check before_e
	say "   F. Security"
	S f_security; P f_live_states
	P f_expire; S f_expect livepull_push_expired
	P f_demote; S f_expect livepull_push_user
	P f_off; S f_expect livepull_push_off
	P f_restore
	P f_busy; S f_expect_busy; P f_unbusy
	say "   G. Page builders and scripts"
	S g_make; P g_verify
	say "   J. Look-alikes on live are never taken over"
	P j_live; S j_staging; P j_verify
	P fp_save before_j; S j_clash; P fp_check before_j; P j_clash_verify
	say "   K. Kinds of content staging doesn't sync aren't offered"
	S k_staging; P k_verify
	say "   L. Polylang translations (when Polylang is on)"
	P fp_save before_l; S l_staging; P l_verify; P l_undo; P fp_check before_l
	say "   M. Checks from the independent review"
	P m_live; S m_types; P m_types_verify
	P m_mid_arm; PULL; S m_mid_staging; P m_mid_verify
	PULL; S m_comment_push; P m_comment_add; P undo_latest; P m_comment_verify
	PULL; S m_cat_make; P m_cat_client; PULL; S m_cat_delete; P m_cat_edit
	P m_undo_refused "Client post edited after the push"; P undo_latest force; P m_cat_verify
	PULL; S m_media_push; P m_media_use; P m_undo_refused "Review image"; P undo_latest force
	say "   N. Checks from the second review"
	P n1_live; PULL; S n1_push; P n1_delete; P undo_latest; P n1_verify
	P n2_live; PULL; S n2_push; P n2_verify
	S n3_push; P n3_mention; P undo_latest
	S n3_push; P n3_icon; P m_undo_refused "Icon image"; P n3_clear; P undo_latest
	S n6_stray
	P n7_live; S n7_staging; P n7_verify
	PULL; S n8_page; P n8_arm; PULL; S n8_push; P n8_verify
	P n9_live; PULL; S n9_push; P n9_remove; P undo_latest; P n9_verify
	say "   O. Checks from the third review"
	P o1_live; PULL; P o1_sell 10; S o1_push; P o1_verify; P o1_sell 5; P m_undo_refused "O1 product"; P undo_latest force; P o1_verify undone
	S o2_push; P o2_order; P o2_undo
	S o3_trash
	S o4_push; P o4_delete; S o4_again; P o4_verify; PULL
	S o5_one; S o5_two; P o5_undo_first
	P o6_narrow; S o6_push; P o6_widen
	P o7_live; PULL; S o7_staging
	S o11_push; P undo_latest; P o11_verify
	say "   Q. Two staging sites"
	PULL; S q_make; P q_other; S q_check; PULL; S q_pulled
	say "   R. Conflicts from the last pull"
	PULL; S r_make; S r_staging; P r_client; wp --path="$LOCAL" --user=1 livepull pull --skip-backup >/dev/null 2>&1; S r_check; P r_verify
	say "   T. Found testing on the real sites"
	PULL; S t_push; P t_client; P t_undo_all; S t_count; S t_bin; wp --path="$LOCAL" --user=1 livepull pull --skip-backup >/dev/null 2>&1; S t_pulled; wp --path="$LOCAL" --user=1 livepull pull --skip-backup >/dev/null 2>&1; S t_pulled2
	say "   H. Randomised rounds"
	for r in $(seq 1 ${LIVEPULL_PUSH_ROUNDS:-12}); do
		S h_staging "$r"; P h_live "$r"
		if [ $((r % 3)) -eq 0 ]; then P fp_save "h$r"; fi
		P h_before "$r"; S h_push "$r"; P h_verify "$r"
		if [ $((r % 3)) -eq 0 ]; then P undo_latest; P fp_check "h$r"; fi
	done
	say "   S. WooCommerce stock and visibility"
	S s1_push; P s1_verify
	P s2_live; PULL; S s2_push; P s2_restock; P undo_latest force; P s2_verify
	P s3_live; PULL; S s3_push; P s3_verify
	S s4_held
	P s5_live; PULL; S s5_push; P s5_verify
	S s6_delete; P s6_verify
	P s7_live; PULL; S s7_push; P undo_latest; P s7_verify
	say "   I. The terminal commands"
	wp --path="$LOCAL" --user=1 post create --post_title="Pushed from the terminal" --post_status=publish >/dev/null
	out=$(wp --path="$LOCAL" --user=1 livepull push --all --yes 2>&1)
	echo "$out" | grep -q "^Success: Pushed" && echo "  [push] PASS: wp livepull push --all works" || echo "  [push] FAIL: wp livepull push --all: $out"
	id=$(wp --path="$LIVE" --user=1 livepull pushes --format=csv 2>/dev/null | sed -n 2p | cut -d, -f1)
	[ -n "$(wp --path="$LIVE" post list --title='Pushed from the terminal' --format=ids)" ] && echo "  [push] PASS: the terminal push reached live" || echo "  [push] FAIL: the terminal push didn't reach live"
	out=$(wp --path="$LIVE" --user=1 livepull push-undo "$id" 2>&1)
	echo "$out" | grep -q "^Success" && echo "  [push] PASS: wp livepull push-undo works" || echo "  [push] FAIL: wp livepull push-undo: $out"
	[ -z "$(wp --path="$LIVE" post list --title='Pushed from the terminal' --format=ids)" ] && echo "  [push] PASS: the terminal undo removed it" || echo "  [push] FAIL: the terminal undo left it"
	say "   U. Restoring and emptying the Bin"
	S u_push; P u_undo; S u_bin; wp --path="$LOCAL" --user=1 livepull pull --skip-backup >/dev/null 2>&1; S u_back; S u_empty; S u_restore
	say "   W. Copy everything needs a grant code; plugin files are approved on live"
	wp --path="$LOCAL" option delete livepull_full_copy_grant >/dev/null 2>&1
	out=$(wp --path="$LOCAL" livepull clone --yes 2>&1)
	echo "$out" | grep -q "needs a grant code from live" && echo "  [push] PASS: W: clone without a code says how to get one, and changes nothing" || echo "  [push] FAIL: W: clone without a code didn't explain how to get one: $(echo "$out" | tail -2)"
	S w_ask; P w_approve; S w_collect; S w_ask; P w_approve decline; S w_declined; S w_ask; P w_approve; P w_late; S w_too_late; P w_revoke
	say "   AA. Who changed what"
	PULL; P aa_live; S aa_preview; wp --path="$LOCAL" --user=1 livepull pull --skip-backup --by="Steve Smith" >/dev/null 2>&1; S aa_by_pulled; wp --path="$LOCAL" --user=1 livepull pull --skip-backup --include-held=all >/dev/null 2>&1; S aa_all_pulled; P aa_log; S ab_replay; S ac_bookkeeping; S ad_detail; P ad_detail; S ae_activity; P ae_activity; S af_menus; P af_menus; S ag_putback; P ag_putback; S ah_quiet; P ah_quiet live; P aa_old_table
	say "   Y. Plugins in line with live"
	P y_setup live; S y_setup local; S y_compare; S y_refused; S y_ask; P w_approve; P y_live_box; S y_collect; S y_update; S y_bad_zip; S y_git_above; P y_revoke; P y_cleanup; S y_cleanup
	say "   Z. Elementor changes and Push to live"
	S z_unsaved
	say "   X. LivePull has its own place in the admin menu"
	CK=$(wp --path="$LOCAL" eval '$e = time() + 3600; echo AUTH_COOKIE . "=" . rawurlencode( wp_generate_auth_cookie( 1, $e, "auth" ) ) . "; " . LOGGED_IN_COOKIE . "=" . rawurlencode( wp_generate_auth_cookie( 1, $e, "logged_in" ) );')
	code=$(curl -s -L -o "$WORK/out-menu.html" -w '%{http_code}' --cookie "$CK" "http://localhost:$LOCAL_PORT/wp-admin/admin.php?page=livepull")
	grep -q 'id="toplevel_page_livepull"' "$WORK/out-menu.html" && echo "  [push] PASS: X: LivePull opens from its own item in the admin menu" || echo "  [push] FAIL: X: LivePull isn't a top-level admin menu item (HTTP $code, $(grep -o '<title>[^<]*' "$WORK/out-menu.html" | head -1))"
	old=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' --cookie "$CK" "http://localhost:$LOCAL_PORT/wp-admin/tools.php?page=livepull&tab=history")
	case "$old" in 302*'/wp-admin/admin.php?page=livepull&tab=history') echo "  [push] PASS: X: old Tools → LivePull links still open it ($old)";; *) echo "  [push] FAIL: X: old Tools → LivePull link: $old";; esac
	other=$(curl -s -o /dev/null -w '%{http_code}' --cookie "$CK" "http://localhost:$LOCAL_PORT/wp-admin/tools.php?page=not-livepull")
	{ [ "$other" = "403" ] || [ "$other" = "404" ] || [ "$other" = "500" ]; } && echo "  [push] PASS: X: other unknown Tools pages aren't redirected ($other)" || echo "  [push] FAIL: X: an unknown Tools page answered $other"
	say "   V. Deleting a second copy of LivePull"
	ids() { wp --path="$LIVE" db query "SELECT COUNT(*) FROM $(wp --path="$LIVE" db prefix)postmeta WHERE meta_key='_livepull_id'" --skip-column-names 2>/dev/null; }
	# Content history only: the activity log rightly records the plugin being deleted.
	logrows() { wp --path="$LIVE" db query "SELECT COUNT(*) FROM $(wp --path="$LIVE" db prefix)livepull_log WHERE source <> 'event'" --skip-column-names 2>/dev/null || echo gone; }
	PL="$LIVE/wp-content/plugins"
	b_ids=$(ids); b_log=$(logrows)
	# An older copy whose clean-up wipes everything, as LivePull's did up to 1.5.0.
	cp -r "$PL/livepull" "$PL/livepull-old-copy"
	printf '%s\n' '<?php' 'defined( "WP_UNINSTALL_PLUGIN" ) || exit;' 'global $wpdb;' '$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '"'"'_livepull_id'"'"'" );' '$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}livepull_log" );' > "$PL/livepull-old-copy/uninstall.php"
	wp --path="$LIVE" --user=1 plugin uninstall livepull-old-copy >/dev/null 2>&1
	[ ! -d "$PL/livepull-old-copy" ] && echo "  [push] PASS: V: the second copy was deleted" || echo "  [push] FAIL: V: the second copy is still there"
	[ "$(ids)" = "$b_ids" ] && [ "$b_ids" -gt 0 ] && echo "  [push] PASS: deleting an older second copy keeps every LivePull ID ($b_ids)" || echo "  [push] FAIL: deleting an older second copy changed the LivePull IDs ($b_ids -> $(ids))"
	[ "$(logrows)" = "$b_log" ] && echo "  [push] PASS: and keeps the change history" || echo "  [push] FAIL: and lost the change history ($b_log -> $(logrows))"
	# A copy with this version's clean-up, run directly (without the active copy's protection).
	cp -r "$PL/livepull" "$PL/livepull-new-copy"
	out=$(wp --path="$LIVE" --user=1 eval 'define( "WP_UNINSTALL_PLUGIN", "livepull-new-copy/livepull.php" ); include WP_PLUGIN_DIR . "/livepull-new-copy/uninstall.php"; echo "RAN";' 2>&1)
	echo "$out" | grep -q "RAN" && [ "$(ids)" = "$b_ids" ] && [ "$(logrows)" = "$b_log" ] && echo "  [push] PASS: this version's clean-up leaves everything while another copy is installed" || echo "  [push] FAIL: this version's clean-up wiped data with another copy installed: $out"
	rm -rf "$PL/livepull-new-copy"
	# When the old copy's uninstall.php can't be removed (e.g. files written over FTP), the
	# database backstop still stops its wipe, and leaves other queries alone.
	cp -r "$PL/livepull" "$PL/livepull-old2"
	out=$(wp --path="$LIVE" --user=1 eval 'LivePull_Config::protect_from_other_copy( "livepull-old2/livepull.php" ); global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '"'"'_livepull_id'"'"'" ); $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}livepull_log" ); delete_option( "livepull_secret" ); wp_cache_flush(); update_option( "livepull_test_other", "kept" ); echo get_option( "livepull_secret" ) ? "SECRET" : "NOSECRET"; echo "|" . get_option( "livepull_test_other" );' 2>&1)
	[ "$(ids)" = "$b_ids" ] && [ "$(logrows)" = "$b_log" ] && echo "$out" | grep -q "^SECRET|kept" && echo "  [push] PASS: the database backstop blocks another copy's wipe and nothing else" || echo "  [push] FAIL: the database backstop: $out ($(ids) IDs, log $(logrows))"
	rm -rf "$PL/livepull-old2"
	# The only copy: deleting it still removes everything, as before.
	wp --path="$LIVE" --user=1 plugin deactivate livepull >/dev/null 2>&1
	wp --path="$LIVE" --user=1 plugin uninstall livepull >/dev/null 2>&1
	[ "$(ids)" = "0" ] && [ "$(logrows)" = "gone" ] && echo "  [push] PASS: deleting the only copy still removes LivePull's IDs and history" || echo "  [push] FAIL: deleting the only copy left data ($(ids) IDs, log $(logrows))"
} | tee "$WORK/out-push.txt"
count "$WORK/out-push.txt"
fi

if [ $# -eq 0 ]; then
	say "5. Multisite networks"
	"$ROOT/tests/multisite.sh" 2>&1 | tee "$WORK/out-multisite.txt" | grep '^  \['
	count "$WORK/out-multisite.txt"
	grep -q '^Multisite tests finished' "$WORK/out-multisite.txt" || { echo "  [multisite] FAIL: the multisite tests didn't finish"; fail=$((fail + 1)); }
fi

say "Result: $pass passed, $fail failed"
[ "${LIVEPULL_TEST_KEEP:-}" = "1" ] || stop_servers
[ "$pass" -gt 0 ] && [ "$fail" -eq 0 ]
