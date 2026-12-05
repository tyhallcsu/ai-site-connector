#!/usr/bin/env bash
# Verify the bootstrap requires every implementation file exactly once.
set -euo pipefail

ROOT_DIR="${1:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# Tokenize first: source text inside comments or string literals is not a
# require_once statement. Ignore whitespace/comments inside real statements,
# so guarded and multiline includes are checked just like single-line ones.
# shellcheck disable=SC2016
php -r '
$collecting = false;
$statement = "";
foreach (token_get_all(file_get_contents($argv[1])) as $token) {
	if (is_array($token) && T_REQUIRE_ONCE === $token[0]) {
		$collecting = true;
		$statement = "require_once ";
		continue;
	}
	if (!$collecting) {
		continue;
	}
	if (";" === $token) {
		echo $statement . ";\n";
		$collecting = false;
		continue;
	}
	if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT, T_WHITESPACE), true)) {
		continue;
	}
	$statement .= is_array($token) ? $token[1] : $token;
}
' "$ROOT_DIR/ai-site-connector.php" > "$WORK/statements"
sed -nE "s/^[[:space:]]*require_once[[:space:]]+AI_SITE_CONNECTOR_DIR[[:space:]]*\\.[[:space:]]*['\"](includes\/[^'\"]+\\.php)['\"][[:space:]]*;.*/\1/p" \
	"$WORK/statements" | LC_ALL=C sort > "$WORK/required"
if [ "$(wc -l < "$WORK/statements")" -ne "$(wc -l < "$WORK/required")" ]; then
	echo "Cannot validate a require_once expression in ai-site-connector.php." >&2
	exit 1
fi
find "$ROOT_DIR/includes" -type f -name '*.php' | sed "s|^$ROOT_DIR/||" | LC_ALL=C sort > "$WORK/present"

if [ ! -s "$WORK/required" ]; then
	echo "No implementation files are required by ai-site-connector.php." >&2
	exit 1
fi
if ! diff -u "$WORK/present" "$WORK/required"; then
	echo "Include mismatch: every includes/*.php file must exist and be required exactly once by ai-site-connector.php." >&2
	exit 1
fi
echo "Bootstrap includes are complete and present."
