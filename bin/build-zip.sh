#!/usr/bin/env bash
# Builds dist/broken-image-fixer-<version>.zip and its SHA-256 checksum.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
version="$(sed -n 's/^ \* Version: *//p' "$root/broken-image-fixer.php" | tr -d '\r ')"
name="broken-image-fixer"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir -p "$root/dist" "$work/$name"
rsync -a --exclude-from="$root/.distignore" "$root/" "$work/$name/"
zip_file="$root/dist/$name-$version.zip"
rm -f "$zip_file"
(cd "$work" && zip -rqX "$zip_file" "$name")
(cd "$root/dist" && shasum -a 256 "$name-$version.zip" > "$name-$version.zip.sha256")
unzip -Z1 "$zip_file"
cat "$zip_file.sha256"
