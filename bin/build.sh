#!/usr/bin/env bash
# Build LivePull into dist/:
#
#   livepull.zip                  The download: updates itself from GitHub releases.
#   livepull-wordpress-org.zip    Same plugin without the self-updater, "Update URI" header, unfiltered HTML path,
#                                 or plugin files from live (WordPress.org plugins only).
#                                 Only used for Plugin Check in CI; never published.
#   wp-sync.zip                   Placeholder for sites on the old WP Sync name.
#
# Usage: bin/build.sh
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIST="$ROOT/dist"
rm -rf "$DIST" && mkdir -p "$DIST"

build() { # edition
	local edition=$1 dir="$DIST/$1/livepull"
	mkdir -p "$dir"
	cp -r "$ROOT/livepull.php" "$ROOT/uninstall.php" "$ROOT/readme.txt" "$ROOT/includes" "$ROOT/assets" "$dir/"
	cp "$ROOT/LICENSE" "$dir/license.txt"
	if [ "$edition" = "wordpress-org" ]; then
		rm "$dir/includes/class-updater.php"
		rm "$dir/includes/class-unfiltered.php"
		rm "$dir/includes/class-plugin-files.php"
		sed -i '/^ \* Update URI:/d' "$dir/livepull.php"
		python3 "$ROOT/bin/org-edition-readme.py" "$dir/readme.txt"
		python3 "$ROOT/bin/org-edition-support-readme.py" "$dir/readme.txt"
	else
		cp "$ROOT/README.md" "$ROOT/CHANGELOG.md" "$dir/"
	fi
	find "$dir" -name '.*' -prune -exec rm -rf {} +
	(cd "$DIST/$edition" && zip -qr "$DIST/$2" livepull)
	rm -rf "$DIST/$edition"
	echo "Built dist/$2"
}

for f in "$ROOT/livepull.php" "$ROOT/uninstall.php" "$ROOT"/includes/*.php; do php -l "$f" >/dev/null; done
build github livepull.zip
build wordpress-org livepull-wordpress-org.zip

# For sites still on WP Sync 0.x (the old name): their updater looks for wp-sync.zip. This
# placeholder replaces WP Sync's code (not its data) and explains how to switch to LivePull.
mkdir -p "$DIST/bridge/wp-sync" && cp "$ROOT/bin/bridge/wp-sync.php" "$DIST/bridge/wp-sync/"
(cd "$DIST/bridge" && zip -qr "$DIST/wp-sync.zip" wp-sync) && rm -rf "$DIST/bridge"
echo "Built dist/wp-sync.zip"

# The receiver for the optional usage stats (tools/) is for the author's own site: it must never ship in a download.
for z in "$DIST"/*.zip; do
	if unzip -Z1 "$z" | grep -qiE '(^|/)(tools|livepull-stats-receiver|tests)(/|$)'; then
		echo "$(basename "$z") contains tools/ or tests/ files; they must stay out of the downloads." >&2
		exit 1
	fi
done

# Checksums: the GitHub download's updater refuses an update that doesn't match.
(cd "$DIST" && for z in *.zip; do sha256sum "$z" > "$z.sha256"; done)
echo "Wrote checksums"
