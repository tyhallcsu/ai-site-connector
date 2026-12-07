#!/usr/bin/env bash
# Review D1 (PR #208, round 2): a stray argument to a no-argument ability
# (whoami, health, ...) throws a PHP Error inside core input validation,
# because the catalog's no_arguments_schema uses a stdClass for properties.
# Needs WordPress 6.9+ with this plugin active: WP_DIR=/path/to/wp.
# Exits non-zero while the defect exists.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
: "${WP_DIR:?set WP_DIR to a WordPress install}"
rsync -a --exclude='.git/' "$ROOT/" "$WP_DIR/wp-content/plugins/ai-site-connector/"
out="$(ASC_IT_FILTER='review r2 D1' php -d error_reporting=0 "$(command -v wp)" --path="$WP_DIR" \
	eval-file "$WP_DIR/wp-content/plugins/ai-site-connector/tests/integration/run.php" --user=admin 2>&1)" && rc=0 || rc=$?
printf '%s\n' "$out" | grep -E '^\s+(ok|FAIL) |^integration:' || true
exit "$rc"
