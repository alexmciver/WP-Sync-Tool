#!/usr/bin/env bash
# Fail if the WordPress.org build still contains the self-updater, an Update URI, or
# plugin code that requests GitHub (api.github.com / raw.githubusercontent.com / github.com
# via wp_remote_* or curl). A Plugin URI or a "report a problem" link is not an HTTP call.
# Usage: bin/check-org-zip.sh [path-to-livepull-wordpress-org.zip]
set -euo pipefail
ZIP="${1:-dist/livepull-wordpress-org.zip}"
if [ ! -f "$ZIP" ]; then
	echo "Missing $ZIP. Run bin/build.sh first." >&2
	exit 1
fi
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
unzip -q "$ZIP" -d "$tmp"
root="$tmp/livepull"
if [ ! -d "$root" ]; then
	echo "The zip does not contain a livepull/ folder." >&2
	exit 1
fi
fail=0
if [ -e "$root/includes/class-updater.php" ]; then
	echo "The WordPress.org zip still contains includes/class-updater.php." >&2
	fail=1
fi
if grep -R -n --include='*.php' -E '^ \* Update URI:' "$root"; then
	echo "The WordPress.org zip still has an Update URI header." >&2
	fail=1
fi
# Requests made by the plugin (not a URL printed for a human to open).
if grep -R -n --include='*.php' --include='*.js' -E "wp_remote_(get|post|head|request|retrieve)|wp_safe_remote_|curl_exec|file_get_contents[^\n]*(github\.com|githubusercontent\.com)" "$root" \
	| grep -E 'github\.com|githubusercontent\.com' ; then
	echo "The WordPress.org zip still makes an HTTP call to GitHub." >&2
	fail=1
fi
if grep -R -n --include='*.php' --include='*.js' -E "https?://(api\.github\.com|raw\.githubusercontent\.com)/" "$root"; then
	echo "The WordPress.org zip still contains an api.github.com or raw.githubusercontent.com URL." >&2
	fail=1
fi
if [ "$fail" -ne 0 ]; then
	exit 1
fi
echo "WordPress.org zip is clean: no self-updater, no Update URI, no GitHub HTTP calls."
