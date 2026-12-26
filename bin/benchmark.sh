#!/usr/bin/env bash
# Seeds a throwaway site and times a full scan. Each turn is a new PHP process with a 128 MB limit.
# Usage: BENCH_POSTS=100000 BENCH_MEDIA=60000 bin/benchmark.sh seed | scan | report | repair
# Needs bin/dev-env.sh start, and a site in .dev/site whose wp-config reads COBIF_DB.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
export COBIF_DB=cobif_bench BENCH_POSTS="${BENCH_POSTS:-100000}" BENCH_MEDIA="${BENCH_MEDIA:-60000}"
wp() { php -d memory_limit="${BENCH_MEMORY:-128M}" "$root/.dev/wp-cli.phar" --path="$root/.dev/site" "$@"; }
rsync -a --delete --exclude-from="$root/.distignore" "$root/" "$root/.dev/site/wp-content/plugins/broken-image-fixer/"
case "${1:-scan}" in
	seed)
		mariadb --no-defaults --socket="$root/.dev/db.sock" -uroot -e "DROP DATABASE IF EXISTS cobif_bench; CREATE DATABASE cobif_bench"
		wp core install --url=http://bench.test --title=Bench --admin_user=admin --admin_password=local-test-only --admin_email=admin@example.org --skip-email
		wp plugin activate broken-image-fixer
		BENCH_MEMORY=1G wp eval-file "$root/tests/performance/seed.php"
		;;
	report) BENCH_MEMORY=512M wp eval-file "$root/tests/performance/report.php" ;;
	repair)
		# Removes every broken image, then undoes it. Changes only the benchmark site.
		for step in remove undo; do
			while :; do
				out="$(wp eval-file "$root/tests/performance/repair.php" "$step")"
				echo "$out"
				grep -q finished <<<"$out" && break
			done
		done
		;;
	scan)
		: > "$root/.dev/bench.log"
		while :; do
			wp eval-file "$root/tests/performance/run.php" | tee -a "$root/.dev/bench.log"
			tail -1 "$root/.dev/bench.log" | grep -q '"status":"\(completed\|cancelled\|failed\)"' && break
		done
		;;
esac
