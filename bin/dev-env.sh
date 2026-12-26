#!/usr/bin/env bash
# Creates an isolated local test environment in .dev/. Never touches other sites.
# Usage: bin/dev-env.sh start | stop
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
dev="$root/.dev"
sock="$dev/db.sock"
mkdir -p "$dev"

running() { mariadb-admin --no-defaults --socket="$sock" -uroot ping >/dev/null 2>&1; }

case "${1:-start}" in
	stop)
		if running; then mariadb-admin --no-defaults --socket="$sock" -uroot shutdown; fi
		;;
	start)
		if [ ! -d "$dev/db/mysql" ]; then
			mariadb-install-db --no-defaults --datadir="$dev/db" --auth-root-authentication-method=normal >/dev/null
		fi
		if ! running; then
			# No network port: only this machine can connect, through the socket file.
			nohup mariadbd --no-defaults --datadir="$dev/db" --socket="$sock" --pid-file="$dev/db.pid" --skip-networking >"$dev/db.log" 2>&1 &
			for _ in $(seq 1 40); do running && break; sleep 0.25; done
			running || { tail -20 "$dev/db.log"; exit 1; }
		fi
		mariadb --no-defaults --socket="$sock" -uroot -e "CREATE DATABASE IF NOT EXISTS cobif_tests; CREATE DATABASE IF NOT EXISTS cobif_tests_ms; CREATE DATABASE IF NOT EXISTS cobif_site;"
		[ -f "$dev/wp-cli.phar" ] || curl -sfL https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar -o "$dev/wp-cli.phar"
		[ -f "$dev/wordpress/wp-load.php" ] || php -d memory_limit=512M "$dev/wp-cli.phar" core download --path="$dev/wordpress" --version="${WP_VERSION:-7.2}"
		echo "Test environment ready."
		;;
	*) echo "Usage: $0 start|stop"; exit 2 ;;
esac
