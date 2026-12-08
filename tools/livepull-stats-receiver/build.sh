#!/usr/bin/env bash
# Build the receiver plugin zip (without its tests).
# Usage: tools/livepull-stats-receiver/build.sh [output.zip]
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
OUT="$(realpath -m "${1:-$HERE/livepull-stats-receiver.zip}")"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp/livepull-stats-receiver"
cp -r "$HERE/livepull-stats-receiver.php" "$HERE/uninstall.php" "$HERE/includes" "$HERE/README.md" "$tmp/livepull-stats-receiver/"
for f in "$tmp"/livepull-stats-receiver/*.php "$tmp"/livepull-stats-receiver/includes/*.php; do php -l "$f" >/dev/null; done
rm -f "$OUT"
(cd "$tmp" && zip -qr "$OUT" livepull-stats-receiver)
echo "Built $OUT"
