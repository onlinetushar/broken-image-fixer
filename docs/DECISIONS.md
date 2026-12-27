# Decisions

## Decided by the owner on 26 December 2026

| # | Question | Answer |
|---|---|---|
| 1 | Approve the architecture and roadmap? | Yes |
| 2 | Should a repair change an article's "last modified" date? | No |
| 3 | May we install PHP, Composer and MariaDB on this Mac? | Yes |

## Decided by the owner on 27 December 2026

| Question | Answer |
|---|---|
| WordPress.org username | `onlinetushar`. The public profile exists |
| Add a maker's name to the plugin name? | Yes: "by ContentOcean" or "by Online Tushar" |

**Chosen: "Broken Image Fixer by Online Tushar".** WordPress.org does not accept plugins that act in a company's name from a personal account, unless the account is clearly the company's, mostly judged by its email address ([FAQ](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/)). The personal name matches the submitting account. It also makes the name less generic. ContentOcean is credited in the README. The slug stays `broken-image-fixer`, and screens inside WordPress use the short name.

## Technical decisions

| Decision | Reason |
|---|---|
| Keep the slug `broken-image-fixer` | Checked again on 27 December 2026 and still free. Final approval rests with WordPress.org |
| Use `cobif_` instead of `bif_` | WordPress.org advises against three-letter prefixes. WP-CLI stays `wp bif` |
| Keep WordPress 6.3 and PHP 7.4 minimums | Key methods worked in the experiments |
| Build a small batch runner | Current Action Scheduler needs WordPress 7.0 and is GPLv3 |
| Add a `batches` table | Reliable bulk progress and undo |
| Rebuild thumbnails ourselves | WordPress ignores sizes deleted from disk |
| Make small targeted edits | Rewriting whole posts can change unrelated formatting |
| Separate file condition from ignored or fixed | Avoids losing the true condition |
| No JavaScript build step | Easier review and fewer dependencies |
| Start the code fresh | The old draft is a small single-file plugin with no saved results, repairs, backup or resume, and its frontend hiding is always on. Its path checks and one-time image fallback are useful ideas |
| Name the position column `location_data`, not `locator` | The SQLite version of WordPress rejects `locator` as a column name. Found in Phase 1 testing |
| Quick scan is preselected; Custom starts with published content, featured images and Media Library ticked | The brief defines Quick without the Media Library, but describes a default that includes it. Both are one click away |
| Treat www and non-www as the same site | Common after a domain change. Other hosts can be added with the `cobif_local_hosts` filter |
| Check images by their first bytes | Works for every format without an image library. A partly damaged image can still pass |
| Do not report a missing pre-scaling original unless content uses it | Many sites delete these on purpose |
| Search one chosen field at a time | Each choice can use an index. Searching everything at once would be slow on large sites |
| Date filter means "first found" | After each scan every image has nearly the same "last checked" date |
| CSV has one line per place, not per image | Editors need the list of articles to fix |
| Give CSS backgrounds in content their own source, `css` | Lets the filter use an index |
| Show only tabs and settings that work | The brief forbids placeholder buttons. Each tab appears with its feature |
| Change a whole tag or block, not one address | An image's ID, size, link and responsive list must change together, or the block editor reports an error |
| Every action except "Check again" has a preview, even Ignore | One habit for every fix, and nothing happens by accident |
| Undoing part of a repair is allowed in any order | Each change stores its own text and position. It is refused only if the content was edited or repaired since |
| Remove the `srcset` when replacing an image | WordPress adds a correct one when the page is shown |
| Leave the wrapper tags of a removed image unless they were made for it | Deleting layout boxes could change a page's design |
| Unknown blocks are never edited when their settings mention the image | Their rules are unknown, so the item is listed for manual repair |
| Limit hidden images to 5,000 | The list is read on every page view that has images |
| Adjust use counts by difference after each post | Recounting a logo used 100,000 times after every post limited repairs to 8 a second. Now several times faster |
| On network activation, prepare other sites when an administrator first visits them | Avoids timeouts on large networks |
| Write product, Elementor and ACF values directly, then clear their caches | Their own save functions change the modified date, which the owner does not want |
| Send checks of other websites through WordPress's bundled request library | The usual functions send one request at a time and look the server up again after the safety check |
| Take any "yes" from a quick HEAD request, but never a "no" | Many servers answer HEAD wrongly. Only a normal request can mark an image as missing |
| Check other websites after the local results are saved | A slow website cannot hold up the report, and cancelling keeps everything found |
| Never edit theme or plugin files | An update would undo the change, and a mistake could break the site |
| Never edit unknown custom fields or Elementor add-ons | Their rules are unknown, so they are listed with an edit link |
| Do not test with unlicensed copies of paid plugins | They often carry malware and may differ from the real product. Paid features stay marked untested |
| Plan one scheduled event at a time instead of a repeating one | No duplicate events, and the chosen hour stays right when clocks change |
| Changes-only scans also check broken and older results again | Files deleted on the server do not change any article's date |
| WP-CLI rebuilds thumbnails but does not replace or remove images | Those need a visual preview before approval |
| Frontend Protection reports nothing back | Reports from visitors would add load and collect data the plugin does not need |
| Write a file beside the target and rename it when undoing an overwrite | A full disk or a crash cannot leave half a picture |
| Frontend Protection waits 0.2 seconds for failures the browser has not reported | The website's own fallback image goes first in every browser |
