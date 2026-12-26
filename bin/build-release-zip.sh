#!/usr/bin/env bash
# Build the plugin ZIP and print its path.
#
#   bin/build-release-zip.sh [VERSION]          GitHub release ZIP (build/ai-site-connector-vX.Y.Z.zip)
#   bin/build-release-zip.sh --wporg [VERSION]  WordPress.org variant (build/wporg/ai-site-connector-wporg-vX.Y.Z.zip)
#
# The WordPress.org variant leaves out the GitHub self-updater and the
# backup/rollback manager: directory guideline 8 forbids plugins that update
# themselves from outside WordPress.org. The plugin loads both files only
# when present, so the rest of the plugin works unchanged without them.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WPORG=0
if [ "${1:-}" = "--wporg" ]; then
	WPORG=1
	shift
fi
VERSION="${1:-}"

if [ -z "$VERSION" ]; then
	VERSION="$(
		grep -E '^[[:space:]]*\*[[:space:]]*Version:' "$ROOT_DIR/ai-site-connector.php" \
			| head -1 \
			| sed -E 's/.*Version:[[:space:]]*//' \
			| tr -d '[:space:]'
	)"
fi

if [ -z "$VERSION" ]; then
	echo "Could not resolve plugin version." >&2
	exit 1
fi

# ASC_BUILD_DIR moves the output (bin/ci-local-wp.sh builds into its own
# scratch directory); the default stays build/.
BUILD_ROOT="${ASC_BUILD_DIR:-$ROOT_DIR/build}"
BUILD_DIR="$BUILD_ROOT"
ZIP_NAME="ai-site-connector-v${VERSION}.zip"
VARIANT_EXCLUDES=()
if [ "$WPORG" -eq 1 ]; then
	BUILD_DIR="$BUILD_ROOT/wporg"
	ZIP_NAME="ai-site-connector-wporg-v${VERSION}.zip"
	VARIANT_EXCLUDES=(
		--exclude='/includes/class-updater.php' --exclude='/includes/class-backup-manager.php'
		--exclude='/scripts/' --exclude='/examples/' --exclude='/docs/'
		--exclude='/README.md' --exclude='/CHANGELOG.md' --exclude='/SECURITY.md'
	)
fi
STAGE_DIR="$BUILD_DIR/ai-site-connector"
ZIP_PATH="$BUILD_DIR/$ZIP_NAME"

rm -rf "$STAGE_DIR" "$ZIP_PATH"
mkdir -p "$STAGE_DIR"

# Package tracked files only, so ignored or untracked local files (editor
# cruft, hook logs, CI scratch files) can never reach the ZIP: copy the
# tracked tree (working-copy contents) to a temp dir, then apply the exclude
# list below to that copy.
SOURCE_DIR="$ROOT_DIR"
if git -C "$ROOT_DIR" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
	TRACKED_DIR="$(mktemp -d)"
	trap 'rm -rf "$TRACKED_DIR"' EXIT
	# Sparse checkouts mark some tracked files skip-worktree and leave them
	# off disk. Copy the files that are present from the working copy, then
	# fill skip-worktree files that are absent from the index, so a sparse
	# checkout still builds the full ZIP.
	PRESENT_LIST="$TRACKED_DIR.present"
	SPARSE_LIST="$TRACKED_DIR.sparse"
	trap 'rm -rf "$TRACKED_DIR" "$PRESENT_LIST" "$SPARSE_LIST"' EXIT
	: > "$PRESENT_LIST"
	: > "$SPARSE_LIST"
	while IFS= read -r -d '' entry; do
		tag="${entry%% *}"
		file="${entry#* }"
		if [ "$tag" = "S" ] && [ ! -e "$ROOT_DIR/$file" ] && [ ! -L "$ROOT_DIR/$file" ]; then
			printf '%s\0' "$file" >> "$SPARSE_LIST"
		else
			printf '%s\0' "$file" >> "$PRESENT_LIST"
		fi
	done < <(git -C "$ROOT_DIR" ls-files -z -t)
	rsync -a --from0 --files-from="$PRESENT_LIST" "$ROOT_DIR/" "$TRACKED_DIR/"
	if [ -s "$SPARSE_LIST" ]; then
		git -C "$ROOT_DIR" checkout-index --ignore-skip-worktree-bits -z --stdin --prefix="$TRACKED_DIR/" < "$SPARSE_LIST"
	fi
	SOURCE_DIR="$TRACKED_DIR"
fi

rsync -a \
	--exclude='.git/' \
	--exclude='.github/' \
	--exclude='.gitignore' \
	--exclude='.DS_Store' \
	--exclude='node_modules/' \
	--exclude='vendor/' \
	--exclude='build/' \
	--exclude='dist/' \
	--exclude='bin/' \
	--exclude='scripts/runtime-test-local.sh' \
	--exclude='tests/' \
	--exclude='*.zip' \
	--exclude='*.log' \
	--exclude='.env' \
	--exclude='.env.*' \
	--exclude='connection-pack.json' \
	--exclude='*-connection-pack.json' \
	--exclude='*.connection-pack.json' \
	--exclude='composer.json' \
	--exclude='composer.lock' \
	--exclude='phpcs.xml.dist' \
	--exclude='phpcs.xml' \
	--exclude='phpunit.xml' \
	--exclude='phpunit.xml.dist' \
	--exclude='assets/brand/' \
	--exclude='TESTING_CHECKLIST.md' \
	--exclude='/CONTRIBUTING.md' \
	--exclude='/docs/BRAND_ASSETS.md' \
	--exclude='/docs/ICON_ARTWORK.md' \
	--exclude='/docs/README_ARTWORK.md' \
	--exclude='/docs/RELEASE_CHECKLIST.md' \
	--exclude='/handoff.md' \
	--exclude='/progress.json' \
	--exclude='/.review/' \
	--exclude='/docs/development/' \
	--exclude='/docs/RELEASE_NOTES_*.md' \
	--exclude='/README.md' \
	--exclude='/docs/RUNTIME_TESTING_REQUIRED.md' \
	--exclude='/examples/' \
	--exclude='/scripts/' \
	--exclude='/CHANGELOG.md' \
	--exclude='/SECURITY.md' \
	--exclude='/languages/*.pot' \
	${VARIANT_EXCLUDES[@]+"${VARIANT_EXCLUDES[@]}"} \
	--include='/docs/RECOVERY.md' \
	--exclude='/docs/*' \
	"$SOURCE_DIR/" "$STAGE_DIR/"

# Size budget (R17-01): the Docs tab and every other in-plugin docs link
# open the GitHub copy at the installed release tag, so the operator guides
# under docs/ are not read from the ZIP. docs/RECOVERY.md stays: the
# updater's failed-rollback notice names that path, and a site that cannot
# reach wp-admin may need the local copy. The WordPress.org variant drops
# docs/ entirely (its /docs/ exclude above matches the directory first).

# Size budget (R5-09, ZIP-BUDGET): README.md is the GitHub landing page
# (readme.txt is the plugin readme, and the admin Docs tab links the
# versioned GitHub copy). ZIP-BUDGET also leaves out of both ZIPs:
#  - CHANGELOG.md and SECURITY.md: readme.txt and the release notes link
#    the GitHub copies; nothing in the plugin reads them.
#  - examples/ (agent bootstrap prompt, connection-pack template, stdio MCP
#    bridge): developer material cloned from the repository; the connection
#    snippets use mcp-remote and never point at a local file.
#  - scripts/: the hosting-auth diagnostic runs on the operator's computer;
#    the 401 hint links the hosting guide at the installed release tag.
#  - languages/*.pot: load_plugin_textdomain() reads .mo files only. The
#    POT stays in the repository and is attached to each GitHub release;
#    languages/index.php keeps the Domain Path folder in the package.

# WordPress.org supplies translations and updates itself. Transform the staging
# tree only, so the GitHub release keeps its translation loader and update docs.
# The GitHub build also declares "Update URI" so WordPress 5.8+ never asks
# WordPress.org about this slug (OPS-02). WordPress.org rejects plugins that
# carry the header, so the directory build drops that one line.
if [ "$WPORG" -eq 1 ]; then
	python3 "$ROOT_DIR/bin/prepare-wporg.py" "$STAGE_DIR"
	MAIN_FILE="$STAGE_DIR/ai-site-connector.php"
	grep -v '^[[:space:]]*\*[[:space:]]*Update URI:' "$MAIN_FILE" > "$MAIN_FILE.tmp"
	mv "$MAIN_FILE.tmp" "$MAIN_FILE"
fi

# Byte-reproducible archive (#101): the same commit gives the same sha256 on
# any machine, so a published asset can be checked by rebuilding its tag.
# Every entry gets the commit time, normalised modes, a fixed (C-locale)
# order, no extra attributes (-X) and UTC DOS timestamps. -9 keeps the ZIP
# inside the size budget (#125).
EPOCH="${SOURCE_DATE_EPOCH:-}"
if [ -z "$EPOCH" ] && git -C "$ROOT_DIR" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
	EPOCH="$(git -C "$ROOT_DIR" log -1 --format=%ct 2>/dev/null || true)"
fi
if [ -z "$EPOCH" ]; then
	# Not a checkout (e.g. a git archive tree): use the newest file time.
	EPOCH="$(find "$STAGE_DIR" -type f -exec stat -c %Y {} + 2>/dev/null || find "$STAGE_DIR" -type f -exec stat -f %m {} +)"
	EPOCH="$(printf '%s\n' "$EPOCH" | sort -n | tail -n1)"
fi
STAMP="$(date -u -d "@$EPOCH" +%Y%m%d%H%M.%S 2>/dev/null || date -u -r "$EPOCH" +%Y%m%d%H%M.%S)"
find "$STAGE_DIR" -type d -exec chmod 755 {} +
find "$STAGE_DIR" -type f -perm -u+x -exec chmod 755 {} +
find "$STAGE_DIR" -type f ! -perm -u+x -exec chmod 644 {} +
find "$STAGE_DIR" -exec env TZ=UTC touch -h -t "$STAMP" {} +

(
	cd "$BUILD_DIR"
	find ai-site-connector -print | LC_ALL=C sort | TZ=UTC zip -q -X -9 -@ "$(basename "$ZIP_PATH")"
)

# ZIP-BUDGET round 2: recompress every entry with zopfli (advzip -z -4).
# Lossless: entries stay standard deflate with the same names, order, times
# and modes; only the compressed streams get about 4% smaller. The output is
# deterministic, so the reproducible-build check still holds. The release
# workflow sets ASC_REQUIRE_ADVZIP=1; a local build without advancecomp
# warns and keeps the plain zip -9 archive.
if command -v advzip >/dev/null 2>&1; then
	advzip -q -z -4 "$ZIP_PATH" >&2
	unzip -tqq "$ZIP_PATH" >&2
elif [ "${ASC_REQUIRE_ADVZIP:-0}" = "1" ]; then
	echo "advzip (advancecomp) is required to build the release ZIP: apt-get install advancecomp, or brew install advancecomp." >&2
	exit 1
else
	echo "warning: advzip (advancecomp) not found; the ZIP is not recompressed and is about 4% larger than the release asset." >&2
fi

echo "$ZIP_PATH"
