#!/usr/bin/env bash
# Verify the bootstrap requires every implementation file exactly once.
set -euo pipefail

ROOT_DIR="${1:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# Match real require_once statements, including the guarded GitHub-only files
# and the WP-CLI bootstrap. Commented-out statements must not count.
sed -nE "s/^[[:space:]]*require_once[[:space:]]+AI_SITE_CONNECTOR_DIR[[:space:]]*\\.[[:space:]]*['\"](includes\/[^'\"]+\\.php)['\"][[:space:]]*;.*/\1/p" \
	"$ROOT_DIR/ai-site-connector.php" | LC_ALL=C sort > "$WORK/required"
find "$ROOT_DIR/includes" -type f -name '*.php' | sed "s|^$ROOT_DIR/||" | LC_ALL=C sort > "$WORK/present"

if [ ! -s "$WORK/required" ]; then
	echo "No implementation files are required by ai-site-connector.php." >&2
	exit 1
fi
if ! diff -u "$WORK/present" "$WORK/required"; then
	echo "Include mismatch: every includes/*.php file must exist and be required exactly once by ai-site-connector.php." >&2
	exit 1
fi
echo "Bootstrap includes are complete and present."
