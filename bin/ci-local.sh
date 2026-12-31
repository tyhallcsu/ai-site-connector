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
# Gates whose tools are missing (pcov for coverage, npm, node, PyYAML, WP-CLI
# 2.12.0, xmllint, rsvg-convert, docker compose) are reported as SKIP, never
# as PASS. tests/ci/test_ci_local.py compares the commands below with the run
# steps in ci.yml, so keep each command spelled as it is there. The WordPress
# runtime smoke (with the integration suite), Admin HTML snapshots and Plugin
# Check run locally with bin/ci-local-wp.sh; the other service-backed jobs
# (version compat, multisite, ZIP install/upgrade) stay manual, see
# docs/RELEASE_CHECKLIST.md.
# Scratch files go under .tmp/.
set -uo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR" || exit 2
mkdir -p "$ROOT_DIR/.tmp/ci-local"
export TMPDIR="$ROOT_DIR/.tmp"
export COMPOSER_PROCESS_TIMEOUT=0
LOG_DIR="$ROOT_DIR/.tmp/ci-local"

# make-pot output differs between WP-CLI builds; ci.yml downloads this one.
WP_CLI_VERSION='2.12.0'

# name|ci job|needs (net, pcov, npm, node, yaml, vendor, wpcli, xmllint,
# rsvg, compose or -)
GATES='composer-validate|coding-standards|-
composer-install|coding-standards|net
composer-audit|coding-standards|net
php-lint|php-lint|vendor
release-helper-tests|coding-standards|-
phpcs|coding-standards|vendor
features-doc|coding-standards|-
phpcs-ruleset-test|coding-standards|vendor
pot|coding-standards|wpcli
phpstan|static-analysis|vendor
phpunit|phpunit|vendor
coverage-floors|coverage|pcov
tested-wordpress|structure|yaml
check-includes|structure|-
ci-helper-tests|structure|yaml
required-files|structure|-
dev-site-guard|structure|-
dev-site-config|structure|compose
hosting-auth-hints|structure|-
check-version|structure|-
forbidden-files|structure|-
svg-markup|assets|xmllint
svg-render|assets|rsvg
admin-js|assets|node
bridge-contract-test|assets|npm
bridge-audit|assets|npm
security-grep|security-grep|-
ci-timeouts|security-grep|-
package-smoke|package-smoke|-
reproducible-zip|package-smoke|-'

# Runs as an if condition, so set -e has no effect in here: chain with && or
# return explicitly.
run_gate() {
	case "$1" in
		composer-validate) composer validate --strict --no-interaction ;;
		composer-install) composer install --no-interaction --prefer-dist --no-progress ;;
		composer-audit) composer audit --no-interaction ;;
		php-lint) composer lint ;;
		release-helper-tests) python3 -B -m unittest discover -s tests -p 'test_release_*.py' ;;
		phpcs) composer phpcs ;;
		features-doc) php bin/generate-features-doc.php --check ;;
		pot) bash bin/make-pot.sh --check ;;
		phpcs-ruleset-test) python3 -B -m unittest discover -s tests/ci -p 'test_phpcs_*.py' ;;
		phpstan) composer phpstan ;;
		phpunit)
			composer test 2>&1 | tee "$LOG_DIR/phpunit.out" || return 1
			grep -Eq '^OK \([1-9][0-9]* tests?,' "$LOG_DIR/phpunit.out" || { echo "PHPUnit executed no tests or did not report OK"; return 1; }
			;;
		coverage-floors)
			vendor/bin/phpunit --configuration tests/phpunit/phpunit.xml \
				--coverage-clover "$LOG_DIR/clover.xml" --coverage-text="$LOG_DIR/coverage.txt" 2>&1 | tee "$LOG_DIR/phpunit.out" || return 1
			grep -Eq '^OK \([1-9][0-9]* tests?,' "$LOG_DIR/phpunit.out" || { echo "PHPUnit executed no tests or did not report OK"; return 1; }
			python3 -B bin/check-coverage.py "$LOG_DIR/clover.xml"
			;;
		tested-wordpress) python3 tests/ci/check-tested-wordpress.py ;;
		check-includes) bash bin/check-includes.sh ;;
		ci-helper-tests) python3 -B -m unittest discover -s tests/ci -p 'test_*.py' ;;
		required-files)
			for f in \
				ai-site-connector.php \
				uninstall.php \
				assets/admin.css \
				assets/admin.js \
				languages/ai-site-connector.pot \
				assets/ai-site-connector-mark-128.png \
				assets/brand/ai-site-connector-mark.svg \
				assets/brand/ai-site-connector-logo.svg \
				assets/brand/ai-site-connector-readme-banner.svg \
				docs/BRAND_ASSETS.md \
				readme.txt \
				README.md \
				LICENSE \
				.gitignore ; do
				test -f "$f" || { echo "missing: $f"; return 1; }
			done
			;;
		dev-site-guard) bash tests/dev-site-guard.sh ;;
		dev-site-config) python3 tests/dev-site-config.py ;;
		hosting-auth-hints) bash tests/hosting-auth-hints.sh ;;
		check-version)
			grep -q "Plugin Name:[[:space:]]*AI Site Connector" ai-site-connector.php &&
				bash bin/check-version.sh
			;;
		forbidden-files)
			forbidden=(
				"node_modules"
				".env"
				"vendor"
				"*.log"
				"connection-pack.json"
				".DS_Store"
			)
			fail=0
			for pat in "${forbidden[@]}"; do
				matches=$(git ls-files "$pat" 2>/dev/null || true)
				if [ -n "$matches" ]; then
					echo "FORBIDDEN: $pat -> $matches"
					fail=1
				fi
			done
			return "$fail"
			;;
		svg-markup) xmllint --noout assets/brand/*.svg ;;
		svg-render)
			rm -rf "$LOG_DIR/svg" && mkdir -p "$LOG_DIR/svg" &&
				rsvg-convert -w 512 -h 512 assets/brand/ai-site-connector-mark.svg -o "$LOG_DIR/svg/mark.png" &&
				rsvg-convert -w 980 assets/brand/ai-site-connector-logo.svg -o "$LOG_DIR/svg/logo.png" &&
				rsvg-convert -w 1200 assets/brand/ai-site-connector-readme-banner.svg -o "$LOG_DIR/svg/banner.png" &&
				test -s "$LOG_DIR/svg/mark.png" &&
				test -s "$LOG_DIR/svg/logo.png" &&
				test -s "$LOG_DIR/svg/banner.png"
			;;
		admin-js)
			node --check assets/admin.js &&
				node --check tests/a11y/admin-a11y.mjs &&
				node --check tests/a11y/axe-rules.mjs &&
				node --check bin/dev-site/admin-audit.cjs &&
				( shopt -s failglob; node --test tests/js/*.test.mjs )
			;;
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
		ci-timeouts) bash tests/ci-timeouts.sh ;;
		package-smoke) bash tests/package-smoke.sh && bash tests/wporg-package.sh ;;
		reproducible-zip)
			first="$(bin/build-release-zip.sh | tail -n1)"
			cp "$first" "$LOG_DIR/first.zip" || return 1
			# The build packages tracked files only, so leave vendor/ and other
			# local files alone; -c skips files a sparse checkout left out.
			git ls-files -z | xargs -0 touch -c || return 1
			second="$(bin/build-release-zip.sh | tail -n1)"
			cmp "$LOG_DIR/first.zip" "$second"
			;;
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
		node) command -v node >/dev/null 2>&1 || echo "node not installed" ;;
		xmllint) command -v xmllint >/dev/null 2>&1 || echo "xmllint not installed (libxml2)" ;;
		rsvg) command -v rsvg-convert >/dev/null 2>&1 || echo "rsvg-convert not installed (librsvg)" ;;
		compose) docker compose version >/dev/null 2>&1 || echo "docker compose CLI not installed (no daemon needed)" ;;
		wpcli)
			grep -Fxq "WP-CLI $WP_CLI_VERSION" <<< "$("${WP_BIN:-wp}" --version 2>/dev/null)" ||
				echo "WP-CLI $WP_CLI_VERSION not found (set WP_BIN)"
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
		-h|--help) sed -n '2,19p' "$0"; exit 0 ;;
		*) echo "Unknown argument: $1" >&2; exit 2 ;;
	esac
	shift
done

if [ -n "$ONLY" ]; then
	for name in $ONLY; do
		# Not a pipe: grep -q can exit first, and pipefail would then report
		# printf's SIGPIPE as an unknown gate.
		grep -q "^${name}|" <<< "$GATES" || { echo "Unknown gate: $name (see --list)" >&2; exit 2; }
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
