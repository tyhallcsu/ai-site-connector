#!/usr/bin/env bash
# D1: languages/ai-site-connector.pot is missing translatable strings that are
# still present in the PHP source (752 msgids dropped by the "regenerate" commit).
# Exits non-zero while the POT is truncated; zero once it is regenerated fully.
set -uo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
POT=languages/ai-site-connector.pot
fail=0
check() {
	local src="$1" s="$2"
	if ! grep -qF -- "$s" "$src"; then echo "SKIP (not in $src): $s"; return; fi
	if ! grep -qF -- "msgid \"$s\"" "$POT"; then
		echo "MISSING from POT (present in $src): $s"; fail=1
	fi
}
check includes/class-access-preview.php "Choose an existing user."
check includes/class-access-preview.php "Application Passwords are turned off for this user by a filter."
check includes/class-access-preview.php "None: any IP address."
check includes/class-access-preview.php "Never expires."
# Authoritative check with the pinned WP-CLI when available.
if command -v wp >/dev/null 2>&1; then
	mkdir -p .tmp
	if ! TMPDIR="$PWD/.tmp" bash bin/make-pot.sh --check >/dev/null 2>&1; then
		echo "bin/make-pot.sh --check: POT is stale"; fail=1
	fi
fi
exit "$fail"
