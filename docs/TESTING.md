# Testing plan

## Results

### Phase 1, 26 December 2026

| Check | Environment | Result |
|---|---|---|
| PHPUnit, single site | WordPress 7.2, PHP 8.6.1, MariaDB 13.1.2 | 15 passed, 1 skipped (multisite only) |
| PHPUnit, multisite | Same | 16 passed |
| Coding standards and PHP 7.4+ compatibility | PHPCS | No issues |
| Plugin Check command | WordPress 7.2 | No errors found |
| Release ZIP: install, activate, open tabs, deactivate, delete | WordPress 6.3.15 / PHP 7.4.33, SQLite | Passed |
| Same | WordPress 7.2 / PHP 8.5.13, SQLite | Passed |
| Live admin pages, settings save, forged save blocked, download | WordPress 7.2, MariaDB | Passed |

**Not tested yet:** MySQL itself (only MariaDB and SQLite), WordPress 6.3 on MariaDB, upgrades from an older schema (none exists), screen readers, and any scan or speed test.

## Run the tests

```bash
composer install
bin/dev-env.sh start
vendor/bin/phpunit
WP_MULTISITE=1 vendor/bin/phpunit
vendor/bin/phpcs
bin/build-zip.sh
bin/smoke.sh 6.3 7.4
bin/dev-env.sh stop
```

The test database lives in the ignored `.dev` folder and accepts no network connections. PHPUnit wipes its own test databases on every run.

## Test matrix
- WordPress 6.3 with PHP 7.4 (minimum)
- WordPress 7.2 with PHP 8.3 and 8.5 (current)
- MySQL and MariaDB
- Single site and multisite

## Layers
1. **Unit:** URL handling, extractors, paths, statuses, CSV safety
2. **Integration:** all 40 fixtures from section 29 of the brief
3. **Failure:** stop a worker mid-batch, run two at once, edit content before undo
4. **External:** simulated 200, 301, 403, 404, 410, 429, 5xx, timeout and private addresses
5. **Performance:** 100,000 posts and 500,000 references, recording time, memory and queries
6. **Interface:** keyboard, screen reader labels, contrast, small screens
7. **Release:** Plugin Check, then install, upgrade, deactivate and uninstall using the final ZIP

Each result will record the date, versions, command and actual outcome.
