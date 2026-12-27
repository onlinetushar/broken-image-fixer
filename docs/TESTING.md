# Testing plan

## Results

### Phase 8, 27 December 2026

The code changed only in how filters and the ignore form are read.

| Check | Environment | Result |
|---|---|---|
| PHPUnit, single site and multisite | WordPress 7.2, PHP 8.6.1, MariaDB 13.1.2 | 157 tests. Single site skips 1 (multisite only). All others passed |
| PHPUnit, single site | WordPress 6.3.15 with its own test library, over a network connection as on GitHub | 157 tests, 1 skipped, all others passed |
| Final ZIP through Plugins → Add Plugin → Upload Plugin: activate, scan, filter, CSV, repair, undo, ignore, settings, deactivate, delete | WordPress 7.2 in Chrome, MariaDB | 18 of 18 passed. No table or option was left after deletion |
| Final ZIP lifecycle | WordPress 6.3.15 / PHP 7.4.33 and WordPress 7.2 / PHP 8.5.13, SQLite | Passed |
| Browser and accessibility checks from Phase 7 | Chrome, Firefox, WebKit | Passed |
| Plugin Check, also with its experimental checks | WordPress 7.2 | No errors found |
| Coding standards; GitHub workflow file with actionlint | | No issues |
| Search of the ZIP for private data | | Nothing found |

**First runs on GitHub.** The full PHPUnit suite had never run on PHP 7.4 before. It found two faults, now fixed:
- With WordPress in a subfolder on PHP 7.4, the site's main folder was not recognised, so some images could not be verified.
- On older WordPress versions, a text with a damaged character was emptied or raised a notice.

A test was added, so there are now 158. GitHub runs them on WordPress 6.3 with PHP 7.4 and MySQL 8.4, WordPress 7.2 with PHP 8.3 and MariaDB 11.4, and WordPress 7.2 with PHP 8.5 and MySQL 8.4, each on a single site and multisite. The current result is on the repository's Actions page.

### Phase 7, 27 December 2026

| Check | Environment | Result |
|---|---|---|
| PHPUnit, single site and multisite | WordPress 7.2, PHP 8.6.1, MariaDB 13.1.2 | 157 tests. Single site skips 1 (multisite only). All others passed |
| Same | WordPress 7.2, PHP 8.6.1, **MySQL 8.4.8** | Same result |
| Same | **WordPress 6.3.15**, PHP 8.6.1, MariaDB 13.1.2 | Same result |
| Real plugins, same checks as Phase 5 | Elementor 4.4.4, WooCommerce 11.4.1, ACF 6.8.13.1, all free versions | 26 of 26 passed |
| Coding standards and PHP 7.4+ compatibility; JavaScript syntax | PHPCS, Node | No issues |
| Plugin Check command | WordPress 7.2 | No errors found |
| Release ZIP lifecycle | WordPress 6.3.15 / PHP 7.4.33 and WordPress 7.2 / PHP 8.5.13, SQLite | Passed |
| Scan, places, repair by keyboard, undo, image picker, Frontend Protection | Chrome 159, Firefox 162, WebKit 27.2 (Safari's engine) | Passed, no JavaScript or PHP errors |
| Accessibility rules, WCAG 2.0 to 2.2 A and AA, with axe-core | Every tab at 1280 and 320 px, plus an image, a preview and a finished repair, in Chrome | No faults left. Some contrast results could not be decided by the tool and were looked at by eye |
| Attacks over HTTP: visitor, editor, forged and missing nonces, plain links, wrong types, 9 bad uploads, a path in a file name | WordPress 7.2 | All refused or made harmless, nothing left behind |
| Every PHP file opened directly | WordPress 7.2 | No output |
| Scheduled scan email over SMTP | A local test mail server | Accepted, accents correct |
| Undo of a thumbnail rebuild started from WP-CLI | WordPress 7.2 | Passed |
| WebP and AVIF thumbnail rebuild | GD | Passed |

**Large site** (100,000 posts, 60,000 media items), 128 MB limit, on a fast Mac:

| Measure | MySQL 8.4.8 | MariaDB 13.1.2 |
|---|---|---|
| Full scan | 63 seconds | 81 seconds, in Phase 6 |
| Broken images found | 2,700, as planted | 2,700, as planted |
| Longest turn (target: under 10 s) | 7.95 seconds | 8.25 seconds, in Phase 6 |
| Most extra memory (target: under 64 MB) | 26.1 MB | 26.9 MB, in Phase 6 |
| Slowest report query | 0.27 seconds | 0.95 seconds, while other tests ran |
| Remove 16,250 images, then undo | Not measured | Every post identical afterwards |

A 5 MB article, one with 10,000 images, and broken HTML and CSS were all read quickly, using about 40 MB at most. One megabyte of unclosed `[gallery` codes took about 6 seconds, because WordPress's own shortcode pattern is slow on it.

**Faults found and fixed**
- Undoing an overwritten file did not check that the old file had been written completely.
- Backslashes in photo details could be lost after a restore.
- A malformed upload could cause an error page.
- A null byte in a path caused an error, and `..` in WordPress's own folder path made undo refuse for no reason.
- Links in opened "places" rows were told apart from text by colour only.
- In Firefox, Frontend Protection sometimes replaced a website's own fallback image (3 of 40 page loads). After the fix, 0 of 50 in each browser.

**Not tested:** Elementor Pro, ACF PRO, older versions of Elementor, WooCommerce and ACF, real shared hosting and network storage, real offloaded media, sending mail over the internet, the Safari app and real phones, screen readers, Imagick, websites behind bot protection, AMP pages, and spreadsheet programs opening the CSV.

### Phase 6, 27 December 2026

| Check | Environment | Result |
|---|---|---|
| PHPUnit, single site | WordPress 7.2, PHP 8.6.1, MariaDB 13.1.2 | 146 passed, 1 skipped (multisite only) |
| PHPUnit, multisite | Same | 147 passed |
| Real plugins, same checks as Phase 5 | Elementor 4.4.4, WooCommerce 11.4.1, ACF 6.8.13.1, all free versions | 26 of 26 passed |
| Coding standards and PHP 7.4+ compatibility | PHPCS | No issues |
| Plugin Check command | WordPress 7.2 | No errors found |
| Release ZIP lifecycle, including changes-only scan, schedule, protection and cleanup | WordPress 6.3.15 / PHP 7.4.33 and WordPress 7.2 / PHP 8.5.13, SQLite | Passed |
| Chrome: Frontend Protection on a public page (responsive, lazy and later-added images, sliders, exclusions, missing placeholder, no endless loop), all scan types, settings, a real scheduled task, 390px width | WordPress 7.2, MariaDB | 36 of 36 passed, no PHP errors |
| WP-CLI: every command, wrong values, dry runs, a real thumbnail rebuild | WordPress 7.2, MariaDB | Passed |

**Large site**, same data as before, 128 MB limit. The Mac was also doing other work.

| Measure | Result |
|---|---|
| Full scan, 160,000 items | 81 seconds, 2,700 broken images, as planted |
| Changes only, nothing changed | 12.4 seconds |
| Changes only, 500 edited posts | 15.1 seconds |
| Changes only, every stored result due for another check | 83 seconds |
| Known broken images | 1.6 seconds |
| Most extra memory in one turn | 26.9 MB (target: under 64 MB) |
| Longest turn | 8.25 seconds (target: under 10) |
| Full scan with WP-CLI | 85 seconds, 150 MB for the whole process including WordPress |
| WP-CLI scan stopped with `kill -9`, then `--resume` | Same 661,200 uses and 2,700 broken images, no duplicates |

Problems found by these tests and fixed: a theme's own endless image retry is now stopped while Frontend Protection is on, and WP-CLI printed far too many progress lines.

**Not tested yet:** sending through a real mail server, Frontend Protection in Safari, Firefox and on AMP pages, and undo of a rebuild started from WP-CLI (it uses the same code as the admin screens).

### Phase 5, 26 December 2026

| Check | Environment | Result |
|---|---|---|
| PHPUnit, single site | WordPress 7.2, PHP 8.6.1, MariaDB 13.1.2 | 125 passed, 1 skipped (multisite only) |
| PHPUnit, multisite | Same | 126 passed |
| Real plugins: create data, break an image, scan, replace, undo, remove, undo, hide | Elementor 4.4.4, WooCommerce 11.4.1, ACF 6.8.13.1, all free versions | 26 of 26 checks passed. Every stored value was identical after undo |
| Coding standards and PHP 7.4+ compatibility | PHPCS | No issues |
| Plugin Check command | WordPress 7.2 | No errors found |
| Release ZIP lifecycle, including a theme background and Additional CSS | WordPress 6.3.15 / PHP 7.4.33 and WordPress 7.2 / PHP 8.5.13, SQLite | Passed |
| New screens in Chrome: settings saved, full scan, places, preview, repair of a post, Elementor page and theme background together, 390px width | WordPress 7.2, MariaDB | Passed, no JavaScript or PHP errors |
| Requests to other websites | Made-up answers for 200, 301, 302, 403, 404, 405, 410, 429, 5xx, timeout, false pages, private addresses; a local web server; and two real addresses on wordpress.org and w.org | Passed |

**Large site**, same data and limits as before. The Mac was also doing other work.

| Measure | Result |
|---|---|
| Full scan, 160,000 items | 76 seconds of working time (54 in Phase 2, when fewer places were read) |
| Broken images found | 2,700, equal to the number planted |
| Repair and undo of 16,250 images | Every post identical after the undo. About 180 to 420 changes a second |
| Most extra memory in one turn | 39.7 MB (target: under 64 MB) |
| Longest turn | 8.0 seconds (target: under 10) |

Problems found by these tests and fixed: Additional CSS could never be repaired because WordPress uses a separate permission for it, and one total failed on SQLite.

**Not tested yet:** Elementor Pro, ACF PRO, older versions of Elementor, WooCommerce and ACF, very large Elementor sites, and other websites behind bot protection.

### Phase 4, 26 December 2026

| Check | Environment | Result |
|---|---|---|
| PHPUnit, single site | WordPress 7.2, PHP 8.6.1, MariaDB 13.1.2 | 95 passed, 1 skipped (multisite only) |
| PHPUnit, multisite | Same | 96 passed |
| Coding standards and PHP 7.4+ compatibility | PHPCS | No issues |
| Plugin Check command | WordPress 7.2 | No errors found |
| Release ZIP lifecycle, including replace, remove, undo, thumbnail rebuild and hide | WordPress 6.3.15 / PHP 7.4.33 and WordPress 7.2 / PHP 8.5.13, SQLite | Passed |
| Blocks after repair, checked by the real block editor: image, linked image, gallery, cover, fixed-background cover, media-text | WordPress 7.2 in Chrome | Valid after replace and after remove. Undo gave back the exact original text |
| Repair screens in Chrome: select a whole list, preview, approve, undo one change, chosen places, Media Library picker, restore a file, rebuild, placeholder, check again, ignore a domain, 390px width | WordPress 7.2, MariaDB | Passed, no JavaScript or PHP errors |

**Large repair** on the benchmark site (100,000 posts), each turn a new PHP process limited to 128 MB, on a fast Mac. Shared hosting will be slower.

| Measure | Result |
|---|---|
| Changes | 16,250 images removed, then all put back |
| Making the preview | about 15 seconds |
| Speed, removing and undoing | about 230 to 450 changes a second |
| Most extra memory in one turn | 39.6 MB (target: under 64 MB) |
| Longest turn | 8.3 seconds (target: under 10) |
| Posts after the undo | Identical to the start: content and modified date |

Two slow queries were found and fixed on the way. The first version managed only 8 changes a second.

**Not tested yet:** rebuilding with Imagick (GD was used), WebP and AVIF rebuilds, offloaded media, other plugins that act when a post is saved, and screen readers.

### Phase 3, 26 December 2026

| Check | Environment | Result |
|---|---|---|
| PHPUnit, single site | WordPress 7.2, PHP 8.6.1, MariaDB 13.1.2 | 53 passed, 1 skipped (multisite only) |
| PHPUnit, multisite | Same | 54 passed |
| Coding standards and PHP 7.4+ compatibility | PHPCS | No issues |
| Plugin Check command | WordPress 7.2 | No errors found |
| Release ZIP lifecycle, including scans, report, title search and CSV | WordPress 6.3.15 / PHP 7.4.33 and WordPress 7.2 / PHP 8.5.13, SQLite | Passed |
| Report in Chrome: filters, search, sorting, places, downloads, settings, 400px width | WordPress 7.2, MariaDB | Passed. No broken image was requested |

**Report speed** on the benchmark site (108,001 images, 661,200 uses), on a fast Mac. "Worst case" marks every local image broken. Each time is for one query, and a list page runs a count and a page query.

| Measure | 2,700 broken | Worst case, 108,000 broken |
|---|---|---|
| Default list | under 0.02 s | under 0.05 s |
| Other filters | under 0.2 s | under 0.5 s |
| Title search, few or no matches | about 1 s | about 1 s |
| Title search matching almost every post | 0.25 s | 1.5 s, so about 3 s for the page. Misses the 1-second target |
| CSV export | 0.5 s, 18,651 lines | 6.4 s, 561,201 lines, about 50 MB peak memory |

**Not tested yet:** spreadsheet programs opening the CSV, and screen readers.

### Phase 2, 26 December 2026

| Check | Environment | Result |
|---|---|---|
| PHPUnit, single site | WordPress 7.2, PHP 8.6.1, MariaDB 13.1.2 | 44 passed, 1 skipped (multisite only) |
| PHPUnit, multisite | Same | 45 passed |
| Coding standards and PHP 7.4+ compatibility | PHPCS | No issues |
| Plugin Check command | WordPress 7.2 | No errors found |
| Release ZIP lifecycle, including two full scans | WordPress 6.3.15 / PHP 7.4.33 and WordPress 7.2 / PHP 8.5.13, SQLite | Passed |
| Scan screen in Chrome: start, pause, page refresh, step, resume, complete, cancel, 400px width | WordPress 7.2, MariaDB | Passed, no JavaScript errors |

**Large-site benchmark.** 100,000 posts, 150,000 revisions, 60,000 Media Library items with real files, 500,000 images in content and 100,000 featured images. Every turn was a new PHP process limited to 128 MB, on a fast Mac with a local database and disk. Shared hosting will be slower.

| Measure | Result |
|---|---|
| Full scan, 160,000 items | 54 seconds of working time |
| Quick scan, 100,000 posts | about 50 seconds |
| Most extra memory in one turn | 30.3 MB (target: under 64 MB) |
| Longest turn | 7.96 seconds (target: under 10) |
| Broken images found | 2,700, equal to the number planted |
| Second scan, worker killed partway with `kill -9` | Resumed after the 60-second lock expired. Same 661,200 uses and 108,001 images, no duplicates |
| Plugin tables | about 460 MB for 661,200 uses |

**Not tested yet:** MySQL itself, real shared hosting, network storage, WordPress 6.3 on MariaDB, screen readers, and scheduled tasks triggered by real site visits (the background task itself is tested).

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
bin/benchmark.sh seed && bin/benchmark.sh scan   # large, about 2 minutes
bin/benchmark.sh report
bin/benchmark.sh repair
bin/dev-env.sh stop
```

To test another database server or WordPress version, set these before `vendor/bin/phpunit`:

| Setting | Meaning |
|---|---|
| `COBIF_SOCKET` | Socket of the database server, for example a local MySQL |
| `COBIF_WORDPRESS` | Name of a WordPress folder inside `.dev` |
| `COBIF_PHPUNIT_DIR` | Full path of the matching WordPress test library |
| `COBIF_DB_SUFFIX` | Added to the test database names, so runs do not collide |

On WordPress 6.3 with a newer PHP, also hide WordPress's own deprecation notices: `php -d error_reporting=22527 vendor/bin/phpunit`.

Real plugins, on a throwaway local site with Elementor, WooCommerce and Advanced Custom Fields active: `wp eval-file tests/compatibility/real-plugins.php`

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
