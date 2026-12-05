#!/usr/bin/env bash
# D1: `wp ai-connector content-inventory --all` (and broken-links --all) now
# walk by after_id, but report the LAST page's `total`, which with after_id
# counts only the rows after it. With more rows than --limit, total != items.
# Uses ASC_WP_DIR (a WordPress install with this plugin active) or builds a
# throwaway SQLite install under $TMPDIR. Exits non-zero while the bug exists.
set -Eeuo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/_wp.sh"
# At least 3 published posts so --limit=1 needs 3+ pages.
for i in 1 2 3; do WPC post create --post_title="ASC D1 $i" --post_status=publish --path="$W" >/dev/null; done

fail=0
INV="$(WPC ai-connector content-inventory --user=admin --all --limit=1 --post_type=post --status=publish --format=json --path="$W")"
ITEMS="$(jq '.items | length' <<<"$INV")"; TOTAL="$(jq '.total' <<<"$INV")"
echo "content-inventory --all --limit=1: items=$ITEMS total=$TOTAL"
[ "$ITEMS" -ge 3 ] || { echo "setup: expected >=3 items" >&2; exit 2; }
[ "$ITEMS" = "$TOTAL" ] || { echo "FAIL: content-inventory --all reports total=$TOTAL for $ITEMS rows" >&2; fail=1; }

BL="$(WPC ai-connector broken-links --user=admin --all --limit=1 --post_type=post --format=json --path="$W")"
SCANNED="$(jq '.posts_scanned' <<<"$BL")"; BTOTAL="$(jq '.total_posts' <<<"$BL")"
echo "broken-links --all --limit=1: posts_scanned=$SCANNED total_posts=$BTOTAL"
[ "$SCANNED" = "$BTOTAL" ] || { echo "FAIL: broken-links --all reports total_posts=$BTOTAL for $SCANNED scanned posts" >&2; fail=1; }
exit $fail
