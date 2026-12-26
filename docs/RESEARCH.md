# Research

Checked on 26 December 2026. Install counts and ratings come from the WordPress.org plugin API and will change.

## 1. Name and slug

| Check | Result |
|---|---|
| WordPress.org API, slug `broken-image-fixer` | "Plugin not found" |
| WordPress.org SVN folder for the slug | 404, not in use |
| WordPress.org plugin page | Redirects to search, no plugin |
| Web and directory search for the exact name | No WordPress plugin with this name found |
| GitHub `onlinetushar/broken-image-fixer` | Does not exist. The local GitHub login is `onlinetushar`, so it can be created there |
| Other GitHub repos with the name | `easrng/broken-image-fixer`, a small unrelated Scratch forum tool |

**Conclusion:** the slug appears free today. It is **not reserved**. WordPress.org decides the slug at review, does not allow names to be reserved, and never changes a slug after approval ([guideline 16](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/), [FAQ](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/)).

**Risk:** the name is descriptive and close to existing names such as "Broken Image Checker". [Plugin Check](https://wordpress.org/plugins/plugin-check/) has a name tool that looks for "generic or overly broad" and similar names, so a reviewer may ask for something more distinctive.

**Fallback:** "ContentOcean Broken Image Fixer", slug `contentocean-broken-image-fixer` (also unused today).

**Not checked:** a legal trademark search, and pending submissions, which are not public.

## 2. Supported versions

| Item | Finding |
|---|---|
| Current WordPress | 7.2 ([version API](https://api.wordpress.org/core/version-check/1.7/)) |
| WordPress 7.0+ minimum PHP | 7.4 ([core announcement](https://make.wordpress.org/core/2026/01/09/dropping-support-for-php-7-2-and-7-3/)) |
| WordPress 6.3 or newer | About 91% of sites ([statistics](https://api.wordpress.org/stats/wordpress/1.0/)) |
| PHP 7.4 alone | About 13% of sites ([statistics](https://api.wordpress.org/stats/php/1.0/)) |

**Conclusion:** the brief's minimums, WordPress 6.3 and PHP 7.4, are sensible. Raising WordPress to 6.5 would drop about 1.7% of sites for little gain.

## 3. Competitors

| Plugin | Installs | Rating | Strength | Gap we can fill |
|---|---|---|---|---|
| [Media File Fixer](https://wordpress.org/plugins/media-file-fixer/) | 40 | None yet | **Closest match.** Resumable scan, preview, undo, thumbnail repair | Its listing says these are not in the free plugin: schedules, email, multi-issue repair, CSV, WooCommerce, ACF, Elementor beyond the Image widget |
| [Broken Link Checker](https://wordpress.org/plugins/broken-link-checker/) | 500,000 | 3.8/5 (608) | Well known, local and cloud modes | Links first. No media repair focus |
| [AIOSEO Broken Link Checker](https://wordpress.org/plugins/broken-link-checker-seo/) | 200,000 | 3.8/5 (91) | Good link workflow | Reviewers report needing an account and card |
| [Broken Media Inspector](https://wordpress.org/plugins/fraew-broken-media-inspector/) | 20 | None yet | Groups by folder, shows usage | Does not repair content |
| [FinderPress Media Auditor](https://wordpress.org/plugins/finderpress-media-auditor/) | 10 | None yet | Batch scan, remote checks | Report only |
| [Image Guardian](https://wordpress.org/plugins/missing-image-medic/) | Under 10 | None yet | Replace and restore | Focuses on standard content only |
| [TSO Image Master](https://wordpress.org/plugins/tso-image-master/) | Under 10 | None yet | URL fix with undo | One part of a large image suite |
| [Broken Image Checker](https://wordpress.org/plugins/broken-image-checker-by-sp/) | 300 | 1 review | Simple | Posts and pages only, no repair |
| [Replace Broken Images](https://wordpress.org/plugins/replace-broken-images/) | 900 | 4 reviews | Simple display fallback | Hides the symptom only |
| [Regenerate Thumbnails](https://wordpress.org/plugins/regenerate-thumbnails/) | 900,000 | 4.6/5 (396) | Trusted | Does not find broken references |

Feature claims come from each plugin's own listing. We did not install or test them.

### Common complaints and our answer

| Complaint seen in reviews | Our answer |
|---|---|
| Working pages reported broken after 403 or 429 responses | Separate statuses; never called missing |
| Account, card or cloud needed | Everything runs locally |
| Thumbnail job always restarts from the beginning | Saved progress and resume |
| Regeneration changed portrait or `-scaled` file names, breaking references | Rebuild the exact recorded filename |
| Placeholder plugin reloaded a page endlessly | One attempt per image, then stop |

### Where we stand out
1. Free scheduling, CSV, bulk repair and bulk undo.
2. WooCommerce, ACF and wider Elementor coverage.
3. Honest "could not verify" results.
4. Built and measured for very large news sites.

"Free with undo" alone is not unique, because Media File Fixer already offers it.

## 4. Technical experiments

Run in temporary WordPress Playground copies on **WordPress 6.3.15 / PHP 7.4** and **WordPress 7.2 / PHP 8.3**. Results matched on both. No client site was used.

| Test | Result | Effect on design |
|---|---|---|
| Delete a thumbnail from disk, then ask WordPress to rebuild missing sizes | **WordPress reports nothing missing and does not rebuild it.** It compares the attachment record, not the disk | We must check the disk and rebuild ourselves |
| Rebuild to the exact recorded filename | Works | Existing URLs keep working |
| Save as an admin, then update with no logged-in user, as cron does | **The iframe was stripped from the post** | Background repairs need a verified user and a before/after check |
| Update a post while keeping its modified date | Works | We can avoid changing "last updated" on news articles |
| Rebuild a block with unusual spacing | Output differs from the original | Make small targeted edits instead of rewriting the whole post |
| Set `src` to `b.jpg` through the HTML API | **Becomes `http://b.jpg`** | Always write full or root-relative URLs |
| Find an image tag's position | Works, but internals differ between versions | Needs a small tested compatibility layer |
| Parse a 6 KB, 5-image post | About 0.1 to 0.2 ms | Parsing is not the bottleneck. Database and disk need real measurement |

The spike used SQLite. It proves **nothing** about MySQL speed or locking.

### Private-network protection
Current patched releases (6.3.15, 7.0.9, 7.2) block private, link-local and reserved IPv4 ranges. The original 6.3 and 7.0 releases blocked fewer. Any plugin can override this check through a filter, and the lookup does not pin the address that is finally contacted. We will use WordPress's check **plus our own**.

## 5. Rules that affect us

- **Prefix:** reviewers say not to use two- or three-letter prefixes ([common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/)). `bif_` is too short, so we will use `cobif_`.
- **External requests** need clear opt-in and disclosure (guideline 7).
- **Admin notices** must stay limited (guideline 11).
- **Readme:** at most 5 tags and a 150-character short description ([readme rules](https://developer.wordpress.org/plugins/wordpress-org/how-your-readme-txt-works/)).
- **WP-Cron** only runs when the site gets visits ([cron handbook](https://developer.wordpress.org/plugins/cron/)).
- **REST routes** need permission callbacks ([REST handbook](https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/)).
- **Tables** use `$wpdb->prefix`, `dbDelta()` and a stored version ([table handbook](https://developer.wordpress.org/plugins/creating-tables-with-plugins/)).
- **Accessibility:** follow the [WordPress accessibility standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/accessibility/).
- **Action Scheduler:** the current [release](https://github.com/woocommerce/action-scheduler) is GPLv3 and needs WordPress 7.0, which conflicts with our licence choice and 6.3 minimum.

## 6. Other references
- [HTML Tag Processor](https://developer.wordpress.org/reference/classes/wp_html_tag_processor/)
- [`wp_update_image_subsizes()`](https://developer.wordpress.org/reference/functions/wp_update_image_subsizes/)
- [Elementor data structure](https://developers.elementor.com/docs/data-structure/)
- [ACF `update_field()`](https://www.advancedcustomfields.com/resources/update_field/) and [image field](https://www.advancedcustomfields.com/resources/image/)
- [Directory asset sizes](https://developer.wordpress.org/plugins/wordpress-org/plugin-assets/)
