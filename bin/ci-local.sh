#!/usr/bin/env bash
# One-command local CI (QA-36): the .github/workflows/ci.yml gates that need
# no database or Docker, run in CI order, with a pass/fail summary.
#
#   bin/ci-local.sh                # every local gate
#   bin/ci-local.sh --list         # print the gate names and exit
#   bin/ci-local.sh --only NAME    # run one gate (repeatable)
#   bin/ci-local.sh --keep-going   # run every gate even after a failure
#   bin/ci-local.sh --offline      # skip gates that need the network (audits, npm)
#
# Gates whose tools are missing (pcov for coverage, npm, PyYAML) are
# reported as SKIP, never as PASS. The WordPress runtime smoke (with the
# integration suite), Admin HTML snapshots and Plugin Check run locally with
# bin/ci-local-wp.sh; the other service-backed jobs (version compat,
# multisite, ZIP install/upgrade) stay manual, see docs/RELEASE_CHECKLIST.md.
# Scratch files go under .tmp/.
set -uo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR" || exit 2
mkdir -p "$ROOT_DIR/.tmp/ci-local"
export TMPDIR="$ROOT_DIR/.tmp"
export COMPOSER_PROCESS_TIMEOUT=0
LOG_DIR="$ROOT_DIR/.tmp/ci-local"

# name|ci job|needs (net, pcov, npm, yaml, vendor or -)
GATES='composer-validate|coding-standards|-
composer-install|coding-standards|net
composer-audit|coding-standards|net
php-lint|php-lint|vendor
release-helper-tests|coding-standards|-
phpcs|coding-standards|vendor
phpcs-ruleset-test|coding-standards|vendor
phpstan|static-analysis|vendor
phpunit|phpunit|vendor
coverage-floors|coverage|pcov
tested-wordpress|structure|yaml
check-includes|structure|-
ci-helper-tests|structure|yaml
dev-site-guard|structure|-
hosting-auth-hints|structure|-
check-version|structure|-
bridge-contract-test|assets|npm
bridge-audit|assets|npm
security-grep|security-grep|-
package-smoke|package-smoke|-'

run_gate() {
	case "$1" in
		composer-validate) composer validate --strict --no-interaction ;;
		composer-install) composer install --no-interaction --no-progress -q ;;
		composer-audit) composer audit --no-interaction ;;
		php-lint) composer lint ;;
		release-helper-tests) python3 -B -m unittest discover -s tests -p 'test_release_*.py' ;;
		phpcs) composer phpcs ;;
		phpcs-ruleset-test) python3 -B -m unittest discover -s tests/ci -p 'test_phpcs_*.py' ;;
		phpstan) composer phpstan ;;
		phpunit)
			composer test 2>&1 | tee "$LOG_DIR/phpunit.out" || return 1
			grep -Eq '^OK \([1-9][0-9]* tests?,' "$LOG_DIR/phpunit.out" || { echo "PHPUnit executed no tests or did not report OK"; return 1; }
			;;
		coverage-floors)
			vendor/bin/phpunit --configuration tests/phpunit/phpunit.xml --coverage-clover "$LOG_DIR/clover.xml" || return 1
			python3 -B bin/check-coverage.py "$LOG_DIR/clover.xml"
			;;
		tested-wordpress) python3 tests/ci/check-tested-wordpress.py ;;
		check-includes) bash bin/check-includes.sh ;;
		ci-helper-tests) python3 -B -m unittest discover -s tests/ci -p 'test_*.py' ;;
		dev-site-guard) bash tests/dev-site-guard.sh ;;
		hosting-auth-hints) bash tests/hosting-auth-hints.sh ;;
		check-version) bash bin/check-version.sh ;;
		bridge-contract-test)
			ASC_BRIDGE_SCRATCH="$LOG_DIR" bash tests/bridge/run.sh
			;;
		bridge-audit)
			rm -rf "$LOG_DIR/bridge-audit" && mkdir -p "$LOG_DIR/bridge-audit" &&
				cp examples/mcp-server/package.json "$LOG_DIR/bridge-audit/" &&
				npm install --prefix "$LOG_DIR/bridge-audit" --package-lock-only --ignore-scripts --no-fund --no-audit &&
				npm audit --prefix "$LOG_DIR/bridge-audit" --omit=dev --audit-level=moderate
			;;
		security-grep) bash tests/security-grep.sh ;;
		package-smoke) bash tests/package-smoke.sh && bash tests/wporg-package.sh ;;
		*) echo "unknown gate: $1" >&2; return 2 ;;
	esac
}

# Prints a reason when a prerequisite is missing, nothing when satisfied.
missing_prerequisite() {
	case "$1" in
		net) [ "$OFFLINE" -eq 1 ] && echo "--offline" ;;
		vendor) [ -x vendor/bin/phpunit ] || echo "vendor/ missing (run composer install)" ;;
		pcov) php -r 'exit(extension_loaded("pcov") || extension_loaded("xdebug") ? 0 : 1);' || echo "no pcov/xdebug coverage driver" ;;
		npm)
			if [ "$OFFLINE" -eq 1 ]; then echo "--offline"
			elif ! command -v npm >/dev/null 2>&1; then echo "npm not installed"; fi
			;;
		yaml) python3 -c 'import yaml' 2>/dev/null || echo "PyYAML missing (pip install -r tests/ci/requirements.txt)" ;;
	esac
}

ONLY=""
KEEP_GOING=0
OFFLINE=0
while [ $# -gt 0 ]; do
	case "$1" in
		--list)
			printf '%s\n' "$GATES" | while IFS='|' read -r name job needs; do
				printf '%-22s %-18s %s\n' "$name" "$job" "$needs"
			done
			exit 0
			;;
		--only) ONLY="$ONLY ${2:?--only needs a gate name} "; shift ;;
		--keep-going) KEEP_GOING=1 ;;
		--offline) OFFLINE=1 ;;
		-h|--help) sed -n '2,16p' "$0"; exit 0 ;;
		*) echo "Unknown argument: $1" >&2; exit 2 ;;
	esac
	shift
done

if [ -n "$ONLY" ]; then
	for name in $ONLY; do
		printf '%s\n' "$GATES" | grep -q "^${name}|" || { echo "Unknown gate: $name (see --list)" >&2; exit 2; }
	done
fi

SUMMARY="$LOG_DIR/summary.txt"
: > "$SUMMARY"
failed=0
while IFS='|' read -r name job needs; do
	if [ -n "$ONLY" ] && [ "${ONLY#* "$name" }" = "$ONLY" ]; then
		continue
	fi
	reason="$(missing_prerequisite "$needs")"
	if [ -n "$reason" ]; then
		printf 'SKIP  %-22s %-18s %s\n' "$name" "$job" "$reason" | tee -a "$SUMMARY"
		continue
	fi
	if [ "$failed" -ne 0 ] && [ "$KEEP_GOING" -eq 0 ]; then
		printf 'SKIP  %-22s %-18s %s\n' "$name" "$job" "earlier gate failed" | tee -a "$SUMMARY"
		continue
	fi
	echo "==> $name ($job)"
	start="$(date +%s)"
	if run_gate "$name" > "$LOG_DIR/$name.log" 2>&1 < /dev/null; then
		status=PASS
	else
		status=FAIL
		failed=1
		tail -n 30 "$LOG_DIR/$name.log"
	fi
	printf '%s  %-22s %-18s %ss  .tmp/ci-local/%s.log\n' "$status" "$name" "$job" "$(($(date +%s) - start))" "$name" | tee -a "$SUMMARY"
done <<< "$GATES"

echo
echo "Local CI summary (also in .tmp/ci-local/summary.txt):"
cat "$SUMMARY"
if [ "$failed" -ne 0 ]; then
	echo "Local CI: FAILED"
	exit 1
fi
echo "Local CI: PASSED (SKIP rows did not run)"
