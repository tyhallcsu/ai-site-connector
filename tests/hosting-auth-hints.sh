#!/usr/bin/env bash
# Run the diagnostic against stubbed HTTP responses; never contact a host.
set -euo pipefail
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
FAKE="$(mktemp -d)"
trap 'rm -rf "$FAKE"' EXIT
cat > "$FAKE/curl" <<'STUB'
#!/bin/sh
for arg in "$@"; do
	if [ "$arg" = '-w' ]; then
		printf 503
		exit 0
	fi
done
printf '{}'
STUB
cat > "$FAKE/jq" <<'STUB'
#!/bin/sh
exit 1
STUB
chmod +x "$FAKE/curl" "$FAKE/jq"
rc=0
out="$(PATH="$FAKE:$PATH" bash "$ROOT_DIR/scripts/diagnose-hosting-auth.sh" \
	http://example.com asc-test TEST_FAKE_KEY 2>&1)" || rc=$?
[ "$rc" -eq 1 ] || { echo "FAIL: expected failed HTTP diagnostic" >&2; exit 1; }
grep -Fq 'WP_DEBUG is not an opt-in.' <<< "$out"
grep -Fq 'Only AI_SITE_CONNECTOR_ALLOW_HTTP=true permits local HTTP.' <<< "$out"
if grep -Fq 'unless WP_DEBUG' <<< "$out"; then
	echo 'FAIL: diagnostic still advertises WP_DEBUG as an HTTP opt-in' >&2
	exit 1
fi
echo 'Hosting diagnostic HTTPS guidance passed (stubbed HTTP).'
