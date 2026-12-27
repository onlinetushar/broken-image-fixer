# Database design

**Status: approved 26 December 2026.** All tables use `{$wpdb->prefix}cobif_` and the site's charset. The brief suggested six tables. This design adds one, `batches`, so a bulk repair can pause, resume and be undone as a unit.

## Tables

### `scans`: one row per scan
| Column | Type | Purpose |
|---|---|---|
| id | bigint unsigned, PK | |
| type, status, phase | varchar(20) | Full, running, content, etc. |
| active | tinyint, null | 1 while unfinished, otherwise null. Its unique key allows only one active scan |
| config | longtext (JSON) | Sources and filters chosen |
| cursor_state | longtext (JSON) | Where to resume |
| items_done, items_total, images_found, images_checked, broken_found | bigint unsigned | Saved counters |
| lock_token | char(36) | Current worker |
| lock_expires, started_at, finished_at, updated_at | datetime (UTC) | |
| active_seconds | int unsigned | Duration without pauses |
| started_by | bigint unsigned | User |
| last_error | varchar(191) | Safe error code |
| summary | longtext (JSON) | Final dashboard figures |

Keys: unique `active`; `status`; `started_at`

### `images`: one row per unique image
| Column | Type | Purpose |
|---|---|---|
| id | bigint unsigned, PK | |
| ref_hash | char(64) | SHA-256 of the normalised URL, or attachment ID and size when there is no URL |
| url | text | Original URL |
| host, filename | varchar(191) | Filter and search |
| attachment_id | bigint unsigned | 0 if none |
| check_status | varchar(30) | File condition |
| detail | varchar(30) | Reason code, such as `external` or `old_size` |
| resolution | varchar(20) | Open, ignored or fixed |
| display_mode | varchar(20) | Normal, hide or placeholder |
| http_code | smallint unsigned | External checks |
| was_broken | tinyint | Whether it was broken when the current scan started. Used to count new and solved problems |
| occurrence_count, content_count | int unsigned | Saved totals |
| last_scan_id | bigint unsigned | |
| first_seen, last_checked, check_expires | datetime | |

Keys: unique `ref_hash`; `(check_status, resolution, id)`; `(host, id)`; `(filename, id)`; `attachment_id`; `check_expires`

### `occurrences`: one row per place an image is used
| Column | Type | Purpose |
|---|---|---|
| id | bigint unsigned, PK | |
| occurrence_hash | char(64) | Object, field, position and image |
| image_id | bigint unsigned | |
| last_scan_id | bigint unsigned | |
| source_type | varchar(30) | Content, featured, Elementor, etc. |
| object_type, post_type | varchar(20) | `post`, `attachment`, `site` or `file` |
| object_id | bigint unsigned | For `site`: 1 theme, 2 widgets. For `file`: a checksum of the file name |
| field_key | varchar(191) | Field name |
| location_data | text (JSON) | Position in the field |
| raw_reference | text | Exact original text |
| content_hash | char(64) | Detects edits since the scan |
| repair_support | varchar(10) | Auto or manual |
| ignored | tinyint | 1 when this place is ignored |

Keys: unique `occurrence_hash`; `(image_id, id)`; `(object_type, object_id)`; `(source_type, image_id)`; `(post_type, image_id)`; `last_scan_id`; `(ignored, image_id)`

### `batches`: one approved repair or undo job
`id`, `batch_uuid` (unique), `action`, `status`, `params` (JSON), `plan_hash`, `total`, `succeeded`, `failed`, `skipped`, `state` (JSON: position, tries, backup size, error), `cursor_id`, `lock_token`, `lock_expires`, `created_by`, `created_at`, `updated_at`, `finished_at`

Statuses: planning, ready (waiting for approval), running, paused, completed, cancelled, failed. A plan that was never approved is deleted when its owner makes another, or by daily cleanup.

### `operations`: one change inside a batch
`id`, `batch_id`, `idempotency_key` (unique), `image_id`, `object_type`, `object_id`, `field_key`, `location_data` (JSON: position and images), `content_hash` (content when planned), `operation`, `status`, `old_fragment`, `new_fragment`, `reversible`, `message_code`, `created_by`, `created_at`, `applied_at`, `undone_at`

Statuses: planned, applied, skipped, conflict, failed, cancelled, undone.

Keys: `(batch_id, status, id)`; `(batch_id, object_type, object_id)`; `image_id`; `(object_type, object_id)`

### `backups`: the original value
`id`, `batch_id`, `object_type`, `object_id`, `field_key`, `previous_value` (longtext), `previous_checksum`, `applied_checksum`, `created_at`, `expires_at`

Keys: unique `(batch_id, object_type, object_id, field_key)`, with a 100-character prefix on `field_key`; `expires_at`

One backup covers a field even when a batch makes several changes in it. The changed text is kept in `operations`, so a full second copy is not needed.

### `ignored`: ignore rules
`id`, `rule_type` (URL, occurrence, domain or source), `rule_hash`, `rule_value`, `created_by`, `created_at`

Key: unique `(rule_type, rule_hash)`

## Rules
- Full-field restore needs the current checksum to match `applied_checksum`. Otherwise it is a conflict for manual review.
- Undoing one change from a batch reverses only that fragment, and only when it can be found exactly. Later repairs or edits to the same field must be undone first.
- After an object is fully rescanned, its old occurrences that were not seen again are removed.
- A cancelled scan never deletes older results.
- Images with no remaining uses are kept until retention cleanup.
- Media Library files are stored as uses with source `media`, and are not counted as places in content.
- Healthy generated sizes are not stored unless content uses them.
- Text indexes stay at 191 characters or less, for older MySQL index limits.

## Options
Settings, schema version, activation state, the Dashboard figures (`cobif_summary`), and the compact list of hidden images (`cobif_display_map`, at most 5,000). `cobif_display_on` is the only one loaded on every page, and exists only while an image is hidden. `cobif_protection` is also loaded on every page, and exists only while Frontend Protection is on. `cobif_baseline` holds the starting point for changes-only scans, and `cobif_schedule_note` the last scheduling problem. Other results never go in options. A 10-minute transient, `cobif_external_pace`, remembers when other websites may be asked again.

## Upgrades, multisite and uninstall
- `dbDelta()` for table changes, with versioned, repeatable data migrations.
- Each multisite site has its own tables, created the first time that site uses the plugin.
- Deactivation stops schedules and keeps data.
- Uninstall removes data **only** if "Remove plugin data on uninstall" is on.

## Suggested retention
Scan history: last 10 scans. Repair logs: 180 days. Backups: 90 days. All three can be changed under Settings. A daily task, Tools and `wp bif cleanup` use the same rules. Before a repair, the preview estimates backup size.
