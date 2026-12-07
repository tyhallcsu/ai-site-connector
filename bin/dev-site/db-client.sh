#!/bin/sh
# Run the database image's own client, including MariaDB images that no
# longer ship the mysql* aliases. Credentials are local synthetic fixtures.
set -eu

export MYSQL_PWD=wordpress
case "${1:-}" in
	ping)
		if command -v mariadb-admin >/dev/null 2>&1; then
			ASC_DEV_DB_CLIENT=mariadb-admin
		else
			ASC_DEV_DB_CLIENT=mysqladmin
		fi
		exec "$ASC_DEV_DB_CLIENT" ping -h 127.0.0.1 -uwordpress --silent
		;;
	dump)
		if command -v mariadb-dump >/dev/null 2>&1; then
			ASC_DEV_DB_CLIENT=mariadb-dump
		else
			ASC_DEV_DB_CLIENT=mysqldump
		fi
		exec "$ASC_DEV_DB_CLIENT" --single-transaction --no-tablespaces -uwordpress wordpress
		;;
	restore)
		if command -v mariadb >/dev/null 2>&1; then
			ASC_DEV_DB_CLIENT=mariadb
		else
			ASC_DEV_DB_CLIENT=mysql
		fi
		exec "$ASC_DEV_DB_CLIENT" -uwordpress wordpress
		;;
	*) echo 'Usage: db-client.sh ping|dump|restore' >&2; exit 2 ;;
esac
