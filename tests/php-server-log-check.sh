#!/usr/bin/env bash
# R16QA-02: fail when the php -S log of a runtime smoke run holds a PHP
# Deprecated, Warning, Notice, Fatal error or Parse error line that points
# into the plugin. runtime-smoke.sh runs with WP_DEBUG on, so these reach
# the server's stderr log, but most of its curl checks read only the status
# code and pass anyway.
#
# Usage: bash tests/php-server-log-check.sh <php-server-log> [allowlist]
#
# The allowlist (default tests/runtime-smoke-log-allowlist.txt) holds one
# extended regular expression per line for known noise; blank lines and
# lines starting with # are ignored. A log line matching any entry is
# skipped. Keep entries narrow and say why each one is there.
set -Eeuo pipefail

LOG_FILE="${1:-}"
ALLOWLIST="${2:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/runtime-smoke-log-allowlist.txt}"
PLUGIN_PATH_MARK='/wp-content/plugins/ai-site-connector/'

if [ -z "$LOG_FILE" ] || [ ! -f "$LOG_FILE" ]; then
	echo "php-server-log-check: log file not found: ${LOG_FILE:-<none>}" >&2
	exit 2
fi

# grep exits 1 on no match; that is the passing case here.
hits="$(grep -E 'PHP (Deprecated|Warning|Notice|Fatal error|Parse error):' "$LOG_FILE" | grep -F "$PLUGIN_PATH_MARK" || true)"

if [ -n "$hits" ] && [ -f "$ALLOWLIST" ]; then
	patterns="$(grep -vE '^[[:space:]]*(#|$)' "$ALLOWLIST" || true)"
	if [ -n "$patterns" ]; then
		# Exit 1 means every hit was allowlisted; 2 is a bad pattern, which
		# must fail loudly rather than silently drop every hit.
		rc=0
		hits="$(printf '%s\n' "$hits" | grep -vE -f <(printf '%s\n' "$patterns"))" || rc=$?
		if [ "$rc" -gt 1 ]; then
			echo "php-server-log-check: invalid pattern in allowlist ${ALLOWLIST}" >&2
			exit 2
		fi
	fi
fi

if [ -n "$hits" ]; then
	count="$(printf '%s\n' "$hits" | wc -l | tr -d ' ')"
	echo "php-server-log-check: FAIL: ${count} PHP deprecation/warning/error line(s) from plugin code in ${LOG_FILE}:" >&2
	printf '%s\n' "$hits" >&2
	exit 1
fi

echo "php-server-log-check: no PHP deprecations, warnings or errors from plugin code."
