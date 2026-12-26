# Decisions

## Decided by the owner on 26 December 2026

| # | Question | Answer |
|---|---|---|
| 1 | Approve the architecture and roadmap? | Yes |
| 2 | Should a repair change an article's "last modified" date? | No |
| 3 | May we install PHP, Composer and MariaDB on this Mac? | Yes |

**Later, before Phase 8:** confirm the WordPress.org username. A profile named `onlinetushar` exists, but its ownership is not verified. No `contentocean` profile was found.

## Technical decisions

| Decision | Reason |
|---|---|
| Keep the name and slug, with a ContentOcean fallback | Appears free; final approval rests with WordPress.org |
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
| Show only tabs and settings that work | The brief forbids placeholder buttons. Each tab appears with its feature |
| On network activation, prepare other sites when an administrator first visits them | Avoids timeouts on large networks |
