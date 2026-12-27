# Command line

These [WP-CLI](https://wp-cli.org) commands suit large sites, because no browser tab or scheduled task is needed. Run them in the WordPress folder. On multisite, add `--url=` to choose the site.

Scanning never changes content or files. Results are the same ones the admin screens show.

## Commands

### `wp bif scan`
Scans and waits until the scan is finished.

| Option | Meaning |
|---|---|
| `--type=quick` | Published content and featured images. The default |
| `--type=full` | Everything the plugin can read |
| `--type=incremental` | Only what changed since the last complete scan, plus stored results that are due for another check |
| `--type=broken` | Known broken images only |
| `--post-type=post,page` | Only these content types, in every status. Replaces `--type` |
| `--resume` | Go on with an unfinished scan |

If the command stops, nothing is lost. WordPress goes on through its scheduled tasks, or use `--resume` after about a minute.

### `wp bif recheck`
Same as `wp bif scan --type=broken`.

### `wp bif cancel`
Cancels the unfinished scan and keeps the results found so far.

### `wp bif status`
Shows the unfinished scan, the last scan and the totals. `--format=table|csv|json|yaml`

### `wp bif list`
Lists images that need attention.

| Option | Meaning |
|---|---|
| `--status=` | For example `missing_original`, `missing_thumbnail`, `missing_attachment`, `broken_local_url`, `broken_external_url`, `invalid_image`, `ignored`, `fixed` |
| `--source=` | For example `content`, `featured`, `elementor`, `acf`, `widget`, `theme` |
| `--post-type=` | Used in this content type |
| `--domain=` | From this domain |
| `--search=` | File name or address contains this text |
| `--limit=` | 100 unless changed. 0 lists all |
| `--format=` | `table`, `csv`, `json`, `yaml`, `ids` or `count` |

### `wp bif export`
Prints a report to save in a file. `--format=csv` has one line per place and accepts the same filters as `list`. `--format=json` is a summary of the last scan.

```bash
wp bif export --format=csv > broken-images.csv
```

### `wp bif regenerate`
Rebuilds missing thumbnails when the original picture still exists. It overwrites nothing and can be undone under Fix History. It needs an administrator's name, because repairs run as the person who approves them.

```bash
wp bif regenerate --user=admin --dry-run   # shows the plan, changes nothing
wp bif regenerate --user=admin             # asks before it starts
wp bif regenerate --user=admin --yes       # does not ask
```

### `wp bif cleanup`
Removes expired backups, old repair logs, old scan records and results that no content uses, as set under Settings. It never touches content or pictures, but it cannot be undone. `--dry-run` only counts; `--yes` skips the question.

## Not available here
Replacing and removing images needs a visual preview, so those repairs are only in the admin screens.

A command that fails ends with exit code 1.
