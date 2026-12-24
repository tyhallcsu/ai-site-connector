#!/usr/bin/env bash
# Run the CI checks that need WordPress and MySQL on this machine (ASC21):
#
#   integration    tests/runtime-smoke.sh: fresh WordPress (latest), REST,
#                  MCP, WP-CLI and the in-WordPress tests/integration suite
#                  (CI job "WordPress runtime smoke")
#   snapshots      tests/admin-snapshot.sh --install: admin HTML compared with
#                  tests/admin-snapshots/html/ (CI job "Admin HTML snapshots")
#   plugin-check   official Plugin Check 2.2.0 on the WordPress.org ZIP,
#                  compared with tests/ci/plugin-check-baseline.json by
#                  bin/check-plugin-check.py (CI job "Official Plugin Check")
#
#   bin/ci-local-wp.sh                       # all three
#   bin/ci-local-wp.sh --only snapshots      # one check (repeatable)
#   bin/ci-local-wp.sh --db docker|homebrew  # pick the MySQL (default: auto)
#   bin/ci-local-wp.sh --keep-going          # run every check after a failure
#
# MySQL: a throwaway "docker run --rm mysql:8.0" container published on a
# free 127.0.0.1 port (datadir on tmpfs), or, without Docker, a private
# Homebrew mysqld with its datadir under .tmp/. Root password is the fixed
# test value asc_test_only. Both are stopped and removed on exit, including
# Ctrl-C. Only what this script started is stopped or deleted.
#
# Every file it writes (WordPress sites, the Plugin Check ZIP build, WP-CLI
# cache, logs) lives under .tmp/ci-local-wp/; TMPDIR points there too. Logs
# for each run stay in .tmp/ci-local-wp/logs/<run id>/. Needs php, wp (the
# WP-CLI phar), mysql, mysqladmin, jq, rsync, curl, unzip, python3 and the
# network (WordPress, Plugin Check downloads). Exit 0 when every selected
# check passed, 1 when one failed, 2 for usage or setup errors.
#
# Docker Desktop forwards each MySQL query through its VM (about 2 ms a
# query), so runs are slower than CI. Measured on an M-series Mac: about
# 10 minutes for integration (3 in CI), 2 for plugin-check, under 1 for
# snapshots; about 12 for all three. Use --only to run fewer.
set -uo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR" || exit 2

CHECKS="integration snapshots plugin-check"
DB_PASSWORD="asc_test_only"
PLUGIN_CHECK_VERSION="2.2.0"
MYSQL_IMAGE="${ASC_MYSQL_IMAGE:-mysql:8.0}"

ONLY=""
DB_MODE="auto"
KEEP_GOING=0
while [ $# -gt 0 ]; do
	case "$1" in
		--only)
			case "${2:-}" in
				integration|snapshots|plugin-check) ONLY="$ONLY $2" ;;
				*) echo "--only needs one of: $CHECKS" >&2; exit 2 ;;
			esac
			shift
			;;
		--db)
			case "${2:-}" in
				auto|docker|homebrew) DB_MODE="$2" ;;
				*) echo "--db needs auto, docker or homebrew" >&2; exit 2 ;;
			esac
			shift
			;;
		--keep-going) KEEP_GOING=1 ;;
		-h|--help) sed -n '2,34p' "$0"; exit 0 ;;
		*) echo "Unknown argument: $1 (see --help)" >&2; exit 2 ;;
	esac
	shift
done
[ -n "$ONLY" ] && CHECKS="$ONLY"

for tool in php wp mysql mysqladmin jq rsync curl unzip python3; do
	command -v "$tool" >/dev/null 2>&1 || { echo "Required command not found: $tool" >&2; exit 2; }
done

# A run killed with SIGKILL (a tool timeout, for example) cannot clean up.
# Its run directory records what it started: owner.pid (this script's pid),
# container.id and mysqld.pid. Clear runs whose owner is gone, touching only
# what that run recorded.
reap_stale_runs() {
	local dir owner id pid
	for dir in "$ROOT_DIR"/.tmp/ci-local-wp/run.*; do
		[ -f "$dir/owner.pid" ] || continue
		owner="$(cat "$dir/owner.pid")"
		case "$owner" in ''|*[!0-9]*) continue ;; esac
		kill -0 "$owner" 2>/dev/null && continue
		echo "Cleaning up a stale run left by pid $owner: ${dir#"$ROOT_DIR"/}"
		if [ -f "$dir/container.id" ] && command -v docker >/dev/null 2>&1; then
			id="$(cat "$dir/container.id")"
			[ -n "$id" ] && docker stop "$id" >/dev/null 2>&1
		fi
		if [ -f "$dir/mysqld.pid" ]; then
			pid="$(cat "$dir/mysqld.pid")"
			# Only a mysqld whose command line names this run's datadir.
			case "$pid" in
				''|*[!0-9]*) ;;
				*) ps -p "$pid" -o command= 2>/dev/null | grep -qF "$dir/mysql" && kill "$pid" 2>/dev/null ;;
			esac
		fi
		rm -rf "$dir"
	done
}

# One run directory per invocation, so two worktrees or runs never share
# files. Everything this script creates lives inside it.
mkdir -p "$ROOT_DIR/.tmp/ci-local-wp"
reap_stale_runs
RUN_DIR="$(mktemp -d "$ROOT_DIR/.tmp/ci-local-wp/run.XXXXXX")" || exit 2
echo "$$" > "$RUN_DIR/owner.pid"
# Logs outlive the run; one directory per run so parallel runs never share
# a report or summary.
RUN_ID="${RUN_DIR##*.}"
LOG_REL=".tmp/ci-local-wp/logs/$RUN_ID"
LOG_DIR="$ROOT_DIR/$LOG_REL"
mkdir -p "$LOG_DIR" "$RUN_DIR/tmp"
export TMPDIR="$RUN_DIR/tmp"
# WP-CLI caches core and plugin downloads under ~/.wp-cli by default; keep
# them in the repo scratch area (kept between runs, it is only downloads).
export WP_CLI_CACHE_DIR="$ROOT_DIR/.tmp/ci-local-wp/wp-cli-cache"
mkdir -p "$WP_CLI_CACHE_DIR"

CONTAINER_ID=""
MYSQLD_PID=""
DB_PORT=""
cleanup() {
	local status=$?
	if [ -n "$CONTAINER_ID" ]; then
		# Started with --rm, so stopping it also removes it and its volumes.
		docker stop "$CONTAINER_ID" >/dev/null 2>&1 || docker rm -f "$CONTAINER_ID" >/dev/null 2>&1 || true
	fi
	if [ -n "$MYSQLD_PID" ] && kill -0 "$MYSQLD_PID" 2>/dev/null; then
		mysqladmin -h 127.0.0.1 -P "$DB_PORT" -u root "-p$DB_PASSWORD" shutdown >/dev/null 2>&1 || kill "$MYSQLD_PID" 2>/dev/null || true
		for _ in $(seq 1 30); do
			kill -0 "$MYSQLD_PID" 2>/dev/null || break
			sleep 1
		done
		kill -0 "$MYSQLD_PID" 2>/dev/null && kill -9 "$MYSQLD_PID" 2>/dev/null
		wait "$MYSQLD_PID" 2>/dev/null || true
	fi
	rm -rf "$RUN_DIR"
	exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 129' HUP
trap 'exit 143' TERM

free_port() {
	# shellcheck disable=SC2016 # PHP code, not shell expansions.
	php -r '$s = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr); if (!$s) { exit(1); } $n = stream_socket_get_name($s, false); echo substr($n, strrpos($n, ":") + 1);'
}

wait_for_mysql() {
	for _ in $(seq 1 60); do
		mysql -h 127.0.0.1 -P "$DB_PORT" -u root "-p$DB_PASSWORD" -e 'SELECT 1' >/dev/null 2>&1 && return 0
		sleep 2
	done
	return 1
}

start_docker_mysql() {
	command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1 || return 1
	local name="asc-ci-local-wp-$$-$RUN_ID"
	echo "==> MySQL: docker run --rm $MYSQL_IMAGE ($name)"
	CONTAINER_ID="$(docker run -d --rm --name "$name" \
		-e MYSQL_ROOT_PASSWORD="$DB_PASSWORD" \
		--tmpfs /var/lib/mysql:rw \
		-p 127.0.0.1::3306 "$MYSQL_IMAGE")" || { CONTAINER_ID=""; return 1; }
	echo "$CONTAINER_ID" > "$RUN_DIR/container.id"
	DB_PORT="$(docker port "$CONTAINER_ID" 3306/tcp | head -n1 | sed 's/.*://')"
	[ -n "$DB_PORT" ] || return 1
	# The image restarts mysqld once after initialising; wait for the
	# final server, not the temporary one.
	wait_for_mysql
}

start_homebrew_mysql() {
	command -v mysqld >/dev/null 2>&1 || { echo "mysqld not found" >&2; return 1; }
	mysqld --version >/dev/null 2>&1 || { echo "mysqld does not start (mysqld --version failed; a broken Homebrew install?)" >&2; return 1; }
	local data="$RUN_DIR/mysql" sock="$RUN_DIR/mysqld.sock"
	# macOS limits Unix socket paths to 104 bytes.
	if [ "${#sock}" -gt 100 ]; then
		echo "Socket path too long for macOS (${#sock} bytes): $sock" >&2
		return 1
	fi
	DB_PORT="$(free_port)" || return 1
	echo "==> MySQL: Homebrew mysqld on 127.0.0.1:$DB_PORT (datadir under .tmp/)"
	mysqld --no-defaults --initialize-insecure --datadir="$data" >"$LOG_DIR/mysqld-init.log" 2>&1 || return 1
	mkdir -p "$RUN_DIR/mysql-tmp"
	mysqld --no-defaults --datadir="$data" --port="$DB_PORT" --bind-address=127.0.0.1 \
		--socket="$sock" --pid-file="$RUN_DIR/mysqld.pid" --tmpdir="$RUN_DIR/mysql-tmp" \
		--mysqlx=OFF --log-error="$LOG_DIR/mysqld.log" &
	MYSQLD_PID=$!
	for _ in $(seq 1 60); do
		mysqladmin -h 127.0.0.1 -P "$DB_PORT" -u root ping --silent >/dev/null 2>&1 && break
		kill -0 "$MYSQLD_PID" 2>/dev/null || return 1
		sleep 1
	done
	mysql -h 127.0.0.1 -P "$DB_PORT" -u root \
		-e "ALTER USER 'root'@'localhost' IDENTIFIED BY '$DB_PASSWORD';" || return 1
	wait_for_mysql
}

case "$DB_MODE" in
	docker) start_docker_mysql ;;
	homebrew) start_homebrew_mysql ;;
	auto)
		start_docker_mysql || {
			if [ -n "$CONTAINER_ID" ]; then
				docker stop "$CONTAINER_ID" >/dev/null 2>&1 || true
				CONTAINER_ID=""
			fi
			echo "Docker MySQL unavailable; falling back to Homebrew mysqld."
			start_homebrew_mysql
		}
		;;
esac || { echo "Could not start a throwaway MySQL (see $LOG_REL/)." >&2; exit 2; }

# Inherited settings must not point the checks at a real site or another
# URL: runtime-smoke.sh force-downloads WordPress into an exported WP_DIR.
unset WP_DIR WP_URL ASC_A11Y ASC_A11Y_REPORT ASC_SNAPSHOT_WP_VERSION
export WP_DB_USER=root WP_DB_PASSWORD="$DB_PASSWORD" WP_DB_HOST="127.0.0.1:$DB_PORT"
export WP_CLI_MEMORY_LIMIT=512M
# tests/wp-cli.sh prepends tests/wp-cli-quiet-deprecations.php so WP-CLI's
# own phar deprecations (WP-CLI 2.12 on PHP 8.5, display_errors=1 as in
# Homebrew PHP) stay out of JSON output. Child processes such as
# WP_CLI::runcommand() in tests/integration do not get that -d flag, so add
# it through an extra ini directory (the leading ":" keeps PHP's own).
mkdir -p "$RUN_DIR/php-ini"
printf 'auto_prepend_file="%s"\n' "$ROOT_DIR/tests/wp-cli-quiet-deprecations.php" > "$RUN_DIR/php-ini/zz-asc-ci-local.ini"
export PHP_INI_SCAN_DIR=":$RUN_DIR/php-ini"

# shellcheck source=tests/wp-cli.sh
source "$ROOT_DIR/tests/wp-cli.sh"

run_integration() {
	WP_DB_NAME=asc_runtime_smoke WP_VERSION=latest WP_PORT="$(free_port)" \
		OPENAPI_OUTPUT="$RUN_DIR/openapi.json" bash tests/runtime-smoke.sh || return 1
	# CI validates the generated OpenAPI document offline when the
	# validator (tests/openapi/requirements.txt) is installed.
	if python3 -c 'import openapi_spec_validator' 2>/dev/null; then
		python3 -B tests/openapi/validate.py "$RUN_DIR/openapi.json" || return 1
	else
		echo "NOTE: openapi-spec-validator not installed; OpenAPI validation step skipped."
	fi
}

run_snapshots() {
	WP_DB_NAME=asc_admin_snapshot bash tests/admin-snapshot.sh --install
}

run_plugin_check() {
	local wp_dir="$RUN_DIR/plugin-check-wp" zip_path report="$LOG_DIR/plugin-check-results.txt"
	mysql -h 127.0.0.1 -P "$DB_PORT" -u root "-p$DB_PASSWORD" \
		-e 'DROP DATABASE IF EXISTS asc_plugin_check; CREATE DATABASE asc_plugin_check;' || return 1
	wp_cli_php core download --path="$wp_dir" --quiet || return 1
	wp_cli_php config create --path="$wp_dir" --dbname=asc_plugin_check --dbuser=root \
		--dbpass="$DB_PASSWORD" --dbhost="127.0.0.1:$DB_PORT" --quiet || return 1
	wp_cli_php core install --path="$wp_dir" --url=http://localhost --title='Plugin Check' \
		--admin_user=admin --admin_password=plugin-check-ci-only --admin_email=admin@example.org \
		--skip-email --quiet || return 1
	wp_cli_php plugin install plugin-check --version="$PLUGIN_CHECK_VERSION" --activate \
		--path="$wp_dir" --quiet || return 1
	zip_path="$(ASC_BUILD_DIR="$RUN_DIR/build" bin/build-release-zip.sh --wporg | tail -n1)" || return 1
	wp_cli_php plugin install "$zip_path" --activate --path="$wp_dir" --quiet || return 1
	wp_cli_php plugin check ai-site-connector --format=json --path="$wp_dir" \
		--require="$wp_dir/wp-content/plugins/plugin-check/cli.php" > "$report" || return 1
	cat "$report"
	python3 bin/check-plugin-check.py "$report"
}

SUMMARY="$LOG_DIR/summary.txt"
: > "$SUMMARY"
failed=0
for check in $CHECKS; do
	if [ "$failed" -ne 0 ] && [ "$KEEP_GOING" -eq 0 ]; then
		printf 'SKIP  %-13s earlier check failed\n' "$check" | tee -a "$SUMMARY"
		continue
	fi
	echo "==> $check (log: $LOG_REL/$check.log)"
	start="$(date +%s)"
	if "run_${check//-/_}" > "$LOG_DIR/$check.log" 2>&1 < /dev/null; then
		status=PASS
	else
		status=FAIL
		failed=1
		tail -n 40 "$LOG_DIR/$check.log"
	fi
	printf '%s  %-13s %4ss  %s/%s.log\n' "$status" "$check" "$(($(date +%s) - start))" "$LOG_REL" "$check" | tee -a "$SUMMARY"
done

echo
echo "Local WordPress CI summary (MySQL: $([ -n "$CONTAINER_ID" ] && echo "docker $MYSQL_IMAGE" || echo "Homebrew mysqld"); also in $LOG_REL/summary.txt):"
cat "$SUMMARY"
if [ "$failed" -ne 0 ]; then
	echo "Local WordPress CI: FAILED"
	exit 1
fi
echo "Local WordPress CI: PASSED"
