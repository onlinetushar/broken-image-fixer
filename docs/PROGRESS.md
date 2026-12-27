# Progress

Last updated: 27 December 2026

Status words: Planned, In progress, Implemented, Tested, Blocked, Completed

| Phase | Status |
|---|---|
| 0. Research and planning | Completed |
| 1. Foundation | Completed |
| 2. Core scanner | Completed |
| 3. Reporting | Completed |
| 4. Repair engine | Completed |
| 5. Advanced integrations | Completed |
| 6. Automation | Completed |
| 7. Quality assurance | Completed |
| 8. Release preparation | Completed. Not yet on WordPress.org |

## Phase 1 features

| Feature | Status |
|---|---|
| Start-up, class loading, activation, deactivation | Tested |
| Seven database tables, repair of missing tables, multisite | Tested |
| Uninstall, with data kept unless the owner chooses removal | Tested |
| Media submenu, permissions, Dashboard empty state | Tested |
| Settings: data removal choice | Tested |
| Tools: system information and download | Tested |
| Other settings, tools and tabs | Planned with their features |

## Phase 2 features

| Feature | Status |
|---|---|
| Quick, Full and Custom scans | Tested |
| Images in post content: tags, responsive and lazy-loaded images, inline backgrounds, gallery shortcodes | Tested |
| Featured images and Media Library, including missing sizes | Tested |
| Local file checks, with uncertain results kept as "unverified" | Tested |
| One record per unique image, one per place used | Tested |
| Batches, adaptive size, pause, resume, step, cancel, crash recovery, damaged-item skipping | Tested |
| Browser and background processing, with a warning when scheduled tasks look unreliable | Tested |
| Progress screen and dashboard figures | Tested |
| Speed settings | Tested |
| Rescan broken images | Tested, in Phase 4 |
| Incremental scans | Tested, in Phase 6 |
| Checking images on other websites, page builders, widgets, theme files | Tested, in Phase 5 |

## Phase 3 features

| Feature | Status |
|---|---|
| Broken Images list: one row per image, sorting, pages, reasons and advice | Tested |
| Filters: problem, where found, content type, domain, date first found | Tested |
| Search: file name or address, post title, attachment ID, post ID | Tested |
| Every place an image is used, with edit and view links | Tested |
| Viewing results while a scan is still running | Tested |
| CSV export of the filtered list, JSON export of a scan summary | Tested |
| Scan history on the Dashboard | Tested |
| Settings: scan type selected first, images per page | Tested |
| WooCommerce and Elementor filters and edit links | Tested, in Phase 5 |

## Phase 4 features

| Feature | Status |
|---|---|
| Preview, approval, backup, check and undo for every repair | Tested |
| Replace or remove an image in content and as a featured image, everywhere or in chosen places | Tested |
| Suggested replacements from the Media Library, never chosen automatically | Tested |
| Rebuild missing thumbnails | Tested |
| Restore a missing or damaged file from an upload | Tested |
| Hide from visitors, or show a placeholder | Tested |
| Ignore an image, one place, a domain or a kind of place | Tested |
| Check broken images again without a full scan | Tested |
| Bulk repairs by selection or for a whole filtered list, with pause, resume and stop | Tested |
| Fix History, undo of a whole repair or single changes, CSV of results, download of original content | Tested |
| Settings: placeholders, days to keep backups and history | Tested |
| Repairs in Elementor, WooCommerce, widgets and ACF fields | Tested, in Phase 5 |

## Phase 5 features

| Feature | Status |
|---|---|
| WooCommerce product images, galleries, variations and descriptions | Tested with the real plugin |
| Elementor images, galleries, carousels, backgrounds, text and new-style images | Tested with the free plugin |
| Elementor Pro widgets and global classes | Not tested; unknown widgets are listed for manual repair |
| ACF image, text editor and group fields | Tested with the free plugin |
| ACF PRO gallery and repeater fields | Tested against the stored format only, not with ACF PRO |
| Other custom fields: plain image addresses, and field names chosen in Settings | Tested, manual repair only |
| Logo, header, background, Additional CSS and Site Editor styles | Tested |
| Block, text, image and gallery widgets | Tested |
| HTML widget | Implemented, not tried separately |
| Patterns, templates, template parts and navigation saved in the database | Implemented; patterns tested |
| Theme files and stylesheets, and plugin stylesheets | Tested, never changed |
| Optional checks of images on other websites | Tested |
| Settings: parts to leave out, own image domains, image fields, checks of other websites | Tested |

## Phase 6 features

| Feature | Status |
|---|---|
| Changes only scan, and a scan of known broken images | Tested |
| Scheduled scans: daily, weekly, monthly or every few days, at a chosen hour. They never repair anything | Tested |
| Next scan, new broken images and scheduling problems on the Dashboard | Tested |
| Email after a scheduled scan | Tested, including a real mail conversation with a local test server. Not sent over the internet |
| Frontend Protection: hide, one placeholder, or one per kind of image, with exclusions | Tested in Chrome, Firefox and WebKit |
| WP-CLI: scan, recheck, cancel, status, list, export, regenerate, cleanup | Tested. See [CLI.md](CLI.md) |
| Tools: test of scheduled tasks, cleanup of old records | Tested |
| Settings: scans to keep, days before a stored result is checked again | Tested |

## Phase 7 work

| Area | Status |
|---|---|
| Security review and live attack tests | Done. Five faults fixed, listed in [SECURITY.md](SECURITY.md) |
| Performance on MySQL and MariaDB, and unusual content | Done. All targets met except one known slow case |
| MySQL 8.4 and WordPress 6.3 on MariaDB | Tested |
| Chrome, Firefox and WebKit | Tested. One Frontend Protection fault fixed |
| Accessibility, keyboard, small screens, right-to-left | Checked by tool and by keyboard. One fault fixed. No screen reader was used |
| Plugin Check | No errors found |
| Remaining limits | Listed in [COMPATIBILITY.md](COMPATIBILITY.md) and [TESTING.md](TESTING.md) |

## Phase 8 work

| Item | Status |
|---|---|
| Name, author and WordPress.org username | Done |
| WordPress.org readme and rule check | Done. See [WORDPRESS-ORG-RULES.md](WORDPRESS-ORG-RULES.md) |
| Icon, banner and six real screenshots | Done |
| User guide, release steps, security policy, contribution guide | Done |
| GitHub issue forms, pull request form and automatic checks | Done. The checks run on GitHub |
| Release ZIP and checksum | Tested, including Upload Plugin in WordPress |
| Project on GitHub | Public since 27 December 2026, approved by the owner |
| Submitting to WordPress.org | Waiting for the owner |

Test evidence is in [TESTING.md](TESTING.md). Nothing has been published.
