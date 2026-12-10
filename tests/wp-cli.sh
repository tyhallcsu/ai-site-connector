#!/usr/bin/env bash
# Shared WP-CLI launcher for the smoke scripts (sourced, not executed).
#
#   source tests/wp-cli.sh; wp_cli_php core version --path=...
#
# R4-16: runs the wp phar through php with tests/wp-cli-quiet-deprecations.php
# prepended, so WP-CLI's own deprecation notices (WP-CLI 2.12 on PHP 8.5)
# stay out of the JSON that jq parses. Deprecations from WordPress or the
# plugin are not filtered. WP_CLI_BIN overrides the wp binary, which must be
# the phar (or another PHP script), not a shell wrapper.
ASC_TESTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WP_CLI_BIN="${WP_CLI_BIN:-$(command -v wp || true)}"

wp_cli_php() {
	php -d "memory_limit=${WP_CLI_MEMORY_LIMIT:-512M}" \
		-d "auto_prepend_file=${ASC_TESTS_DIR}/wp-cli-quiet-deprecations.php" \
		"$WP_CLI_BIN" "$@"
}
