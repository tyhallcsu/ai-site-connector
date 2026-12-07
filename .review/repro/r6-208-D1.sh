#!/usr/bin/env bash
# Review D1 (PR #208, round 6): wp_create_redirect accepts a redirect whose
# target already redirects back to its source, creating an infinite loop.
# Needs a WordPress install with this plugin active: WP_DIR=/path/to/wp. Exits non-zero while the defect exists.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
: "${WP_DIR:?set WP_DIR to a WordPress install}"
rsync -a --exclude='.git/' --exclude='.tmp/' "$ROOT/" "$WP_DIR/wp-content/plugins/ai-site-connector/"
out="$(ASC_IT_FILTER='review r6 D1' php -d error_reporting=0 "$(command -v wp)" --path="$WP_DIR" \
	eval-file "$WP_DIR/wp-content/plugins/ai-site-connector/tests/integration/run.php" --user=admin 2>&1)" && rc=0 || rc=$?
printf '%s\n' "$out" | grep -E '^\s+(ok|FAIL) |^integration:' || true
exit "$rc"
