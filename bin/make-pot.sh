#!/usr/bin/env bash
# Regenerate or check languages/ai-site-connector.pot (UX-06).
#
#   bin/make-pot.sh           # rewrite the committed POT
#   bin/make-pot.sh --check   # fail when the committed POT is stale (CI)
#
# Needs WP-CLI 2.12.0 (wp i18n make-pot); CI pins that version because
# make-pot output differs between builds. Source locations are left out so
# the POT changes only when translatable strings change, not when code moves.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
POT="$ROOT_DIR/languages/ai-site-connector.pot"
WP_BIN="${WP_BIN:-wp}"
CHECK=0
case "${1:-}" in
	"") ;;
	--check) CHECK=1 ;;
	*) echo "Unknown argument: $1" >&2; exit 2 ;;
esac

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/asc-pot.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT
OUT="$TMP_DIR/ai-site-connector.pot"

"$WP_BIN" i18n make-pot "$ROOT_DIR" "$OUT" \
	--slug=ai-site-connector \
	--domain=ai-site-connector \
	--exclude=vendor,tests,build,dist,bin,docs,examples,node_modules,assets/brand,.tmp,.claude,.review \
	--no-location \
	--skip-audit \
	--headers='{"Report-Msgid-Bugs-To":"https://github.com/tyhallcsu/ai-site-connector/issues"}' \
	--quiet

# Volatile header lines: generation time, generator, plugin version, year.
normalize() {
	grep -vE '^"(POT-Creation-Date|X-Generator|Project-Id-Version): |^# Copyright \(C\) ' "$1"
}

if [ "$CHECK" -eq 1 ]; then
	if [ ! -f "$POT" ]; then
		echo "Missing $POT. Run bin/make-pot.sh and commit the result." >&2
		exit 1
	fi
	if ! diff -u <(normalize "$POT") <(normalize "$OUT"); then
		echo "languages/ai-site-connector.pot is stale. Run bin/make-pot.sh and commit the result." >&2
		exit 1
	fi
	echo "POT is up to date ($(grep -c '^msgid ' "$POT") msgids)."
	exit 0
fi

mkdir -p "$(dirname "$POT")"
cp "$OUT" "$POT"
echo "Wrote $POT ($(grep -c '^msgid ' "$POT") msgids)."
