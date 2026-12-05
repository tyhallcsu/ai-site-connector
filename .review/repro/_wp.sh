#!/usr/bin/env bash
# Shared setup: sets W to a WordPress install with this plugin active (ASC_WP_DIR,
# or a throwaway SQLite install under $TMPDIR). Defines WPC (wp without PHP deprecation noise).
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WPC() { wp "$@" 2>/dev/null | grep -v "^Deprecated: \|^PHP Deprecated: \|^$"; }
W="${ASC_WP_DIR:-}"
if [ -z "$W" ]; then
	W="${TMPDIR:-/tmp}/asc-d1-wp"
	if [ ! -f "$W/wp-config.php" ]; then
		mkdir -p "$W"
		TARBALL="$(ls ~/.wp-cli/cache/core/wordpress-*-en_US.tar.gz 2>/dev/null | head -1)"
		if [ -n "$TARBALL" ]; then tar -xzf "$TARBALL" -C "$W" --strip-components=1; else WPC core download --path="$W"; fi
		curl -sSL -o "$W/sqlite.zip" https://downloads.wordpress.org/plugin/sqlite-database-integration.zip
		(cd "$W/wp-content/plugins" && unzip -q -o "$W/sqlite.zip")
		sed -e "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$W/wp-content/plugins/sqlite-database-integration#" \
			-e "s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#" \
			"$W/wp-content/plugins/sqlite-database-integration/db.copy" > "$W/wp-content/db.php"
		ln -sfn "$REPO" "$W/wp-content/plugins/ai-site-connector"
		WPC config create --dbname=wp --dbuser=x --dbpass=x --skip-check --path="$W" >/dev/null
		WPC core install --url=http://127.0.0.1:8799 --title=t --admin_user=admin --admin_password=admin \
			--admin_email=a@example.invalid --skip-email --path="$W" >/dev/null
		WPC plugin activate ai-site-connector --path="$W" >/dev/null
	fi
fi
