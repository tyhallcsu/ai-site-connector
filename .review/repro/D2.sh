#!/usr/bin/env bash
# D2: the PR exposes wp_purge_cache / wp_upload_media over MCP (not read-only,
# but not write_content), so the unchanged integration test
# "mcp protocol: readOnlyHint is false for every tool that needs write_content (API-07)"
# in tests/integration/test-mcp-protocol.php now fails: the integration suite
# (tests/runtime-smoke.sh) is red. Exits non-zero while it fails.
set -Eeuo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/_wp.sh"
OUT="$(cd "$W" && ASC_IT_FILTER='(API-07)' wp eval-file wp-content/plugins/ai-site-connector/tests/integration/run.php --user=admin 2>&1 | grep -v -i deprecated || true)"
echo "$OUT" | tail -3
grep -q 'integration: 1 passed, 0 failed' <<<"$OUT"
