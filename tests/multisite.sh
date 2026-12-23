#!/usr/bin/env bash
# LivePull on multisite networks: Copy everything from one site of a live network into a single
# site, pulling from it, and deleting LivePull from a network.
#
# Same requirements and DB_* / LIVEPULL_TEST_CORE settings as tests/run.sh, which runs this too.
# Usage: tests/multisite.sh
set -uo pipefail
export WP_CLI_ALLOW_ROOT=1

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WORK="${LIVEPULL_TEST_DIR:-/tmp/livepull-test}/multisite"
DB_USER="${DB_USER:-root}"; DB_PASS="${DB_PASS:-}"; DB_HOST="${DB_HOST:-127.0.0.1}"
NET="$WORK/network"; ONE="$WORK/single"
NET_URL="http://localhost:8103"; ONE_URL="http://localhost:8104"
export LIVEPULL_TEST_STATE="$WORK/state" LIVEPULL_TEST_LIB="$ROOT/tests/lib.php"
T="$ROOT/tests/multisite.php"

mysql_q() { mysql -u"$DB_USER" ${DB_PASS:+-p"$DB_PASS"} -h"$DB_HOST" -e "$1"; }
stop_servers() { pkill -f "php -S localhost:810[34]" 2>/dev/null; true; }
trap stop_servers EXIT

files() { # dir db prefix
	mysql_q "DROP DATABASE IF EXISTS $2; CREATE DATABASE $2;"
	rm -rf "$1"
	if [ -n "${LIVEPULL_TEST_CORE:-}" ]; then cp -r "$LIVEPULL_TEST_CORE" "$1"; else wp core download --path="$1" --quiet; fi
	wp config create --path="$1" --dbname="$2" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --dbprefix="$3" --quiet --skip-check
	mkdir -p "$1/wp-content/plugins/livepull"
	cp -r "$ROOT/livepull.php" "$ROOT/includes" "$ROOT/assets" "$ROOT/uninstall.php" "$1/wp-content/plugins/livepull/"
}
single() { # prefix: a fresh single site
	pkill -f "php -S localhost:8104" 2>/dev/null
	files "$ONE" livepull_ms_one "$1"
	wp core install --path="$ONE" --url="$ONE_URL" --title="Single" --admin_user=localadmin --admin_password=local --admin_email=local@example.com --skip-email --quiet
	wp plugin activate livepull --path="$ONE" --quiet
	(cd "$ONE" && nohup php -S localhost:8104 > "$WORK/8104.log" 2>&1 &)
	sleep 1
}
N() { local site=$1; shift; wp --path="$NET" --url="$NET_URL$site" eval-file "$T" "$@" 2>&1 | sed 's#^#  [multisite] #'; }
O() { wp --path="$ONE" --user=1 eval-file "$T" "$@" 2>&1 | sed 's#^#  [multisite] #'; }
clone_from() { # network site path, user making the grant
	local code grant out
	code=$(wp --path="$NET" --url="$NET_URL$1" livepull key | grep -o 'livepull1:[A-Za-z0-9+/=]*')
	grant=$(wp --path="$NET" --url="$NET_URL$1" livepull copy-allow --user="$2" | head -1)
	wp --path="$ONE" --user=1 livepull connect "$code" >/dev/null
	export LIVEPULL_TEST_GRANT="$grant"
	O refused "$1"
	out=$(wp --path="$ONE" --user=1 livepull clone --yes --grant="$grant" 2>&1)
	echo "$out" | grep -q '^Success:' && echo "  [multisite] PASS: Copy everything from ${1:-/} finishes" || echo "  [multisite] FAIL: Copy everything from ${1:-/}: $(echo "$out" | tail -3)"
}

mkdir -p "$WORK"; rm -rf "$WORK/state"; mkdir -p "$WORK/state"
stop_servers
echo "== Setting up a network (/, /two/, /three/) and a single site"
files "$NET" livepull_ms_net wp_
wp core multisite-install --path="$NET" --url="$NET_URL" --title="Network" --admin_user=netadmin --admin_password=net --admin_email=net@example.com --skip-email --quiet
wp site create --path="$NET" --url="$NET_URL" --slug=two --title="Site two" --quiet
wp site create --path="$NET" --url="$NET_URL" --slug=three --title="Site three" --quiet
wp plugin activate livepull --network --path="$NET" --url="$NET_URL" --quiet
(cd "$NET" && PHP_CLI_SERVER_WORKERS=4 nohup php -S localhost:8103 "$ROOT/tests/router.php" > "$WORK/8103.log" 2>&1 &)
N / people
for s in / /two/ /three/; do N $s content; done

echo "== Copy everything from a sub-site (local tables start with wp_ too)"
single wp_
clone_from /two/ netadmin
O verify /two/

echo "== Pulling an edit from it"
N /two/ edit
O edit_here
wp --path="$ONE" --user=1 livepull pull --skip-backup >/dev/null 2>&1
O verify_pull

echo "== Copy everything from the main site (different table prefix)"
single loc_
clone_from / netadmin
O verify /

echo "== A site with no administrator of its own"
single loc_
clone_from /three/ netadmin
O verify /three/

echo "== Deleting LivePull from the network"
for s in / /two/ /three/; do N $s before_uninstall; done
wp --path="$NET" --url="$NET_URL" --user=netadmin plugin deactivate livepull --network --quiet >/dev/null 2>&1
wp --path="$NET" --url="$NET_URL" --user=netadmin plugin uninstall livepull --quiet 2>&1 | grep -v '^Success' | sed 's#^#  [multisite] #'
for s in / /two/ /three/; do N $s verify_uninstall; done
echo "Multisite tests finished"
