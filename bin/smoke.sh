#!/usr/bin/env bash
# Tests the built ZIP in WordPress Playground. Usage: bin/smoke.sh <wp version> <php version>
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
share="$(mktemp -d)"
trap 'rm -rf "$share"' EXIT
cp "$root"/dist/broken-image-fixer-*.zip "$share/plugin.zip"
cp "$root/tests/smoke/smoke.php" "$share/"
echo '{"steps":[{"step":"runPHP","code":"<?php require \"/share/smoke.php\";"}]}' > "$share/blueprint.json"
npx -y @wp-playground/cli@latest run-blueprint --wp="$1" --php="$2" --blueprint="$share/blueprint.json" --mount="$share:/share" >"$share/log.txt" 2>&1 || { tail -20 "$share/log.txt"; exit 1; }
cat "$share/result.json"
if grep -q ': false' "$share/result.json" || ! grep -q '"plugin_errors": \[\]' "$share/result.json"; then exit 1; fi
