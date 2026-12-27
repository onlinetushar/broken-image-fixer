# Architecture

**Status: approved 26 December 2026.**

## Overview

```text
Admin screens / WP-CLI / WP-Cron
              |
        REST + services  (permissions, validation)
              |
   Scan runner ---------- Repair runner
      |                       |
  Sources -> Extractors    Plan -> Preview -> Backup -> Apply -> Verify
      |                       |
  Resolver -> Validators   Source adapters (posts, Elementor, WooCommerce...)
              |
        Repositories -> custom tables
```

- Namespace `ContentOcean\BrokenImageFixer`
- Prefix `cobif_` for tables, options, hooks and REST; WP-CLI keeps `wp bif`
- Plain PHP and JavaScript, no build step and no runtime libraries
- One submenu under Media with six tabs. Assets load on that screen only

## Scanning

1. A **source** reads one page of records by ID cursor, never by offset.
2. **Extractors** return structured references. HTML uses `WP_HTML_Tag_Processor`, blocks use `parse_blocks()`, Elementor uses decoded JSON, and CSS uses a small tokenizer that reads `url()` safely.
3. The **resolver** normalises each reference while keeping the original text, and links it to an attachment where possible.
4. Unique images are saved once. Each use is saved as an occurrence.
5. **Validators** check each unique image once.

Local checks use the disk. If media offloading or a CDN is detected, a file absent from disk becomes "unverified". The same applies to a missing file outside uploads when its folder does not exist, because a rewrite rule or image service may supply it. A size suffix is treated as a WordPress thumbnail only when the attachment record confirms it.

### Batches and recovery
- One active job at a time, protected by an atomic database lock with an expiry time.
- A tick stops at about 8 seconds, or at 70% of available memory, then saves its cursor.
- Batch size grows or shrinks to fit the time target.
- Work repeated after a crash updates the same rows instead of adding duplicates.
- Three things can advance a job: the open browser tab, WP-Cron, or WP-CLI. All use the same lock.
- If WP-Cron is disabled or late, the Scan screen explains it and offers a server cron command.

### Scan phases
`content`, `media`, `site` (theme settings and widgets), `files` (theme and plugin files), `recheck` (stored results that are due again), `link` (match missing files to attachments in large groups, because WordPress has no index for that search), `clean` (remove results for deleted content), `external` (ask other websites, when allowed) and `totals`. A cancelled scan goes straight to `totals`.

After a failure the batch shrinks to one item. An item that fails repeatedly is skipped and its ID is shown. Repeated database errors stop the scan, which can then be resumed.

### Incremental scans
A changes-only scan reads content that is new or was modified since the last complete scan, plus theme settings, widgets and theme files. **Then it rechecks stored images that are broken, unclear, or were last checked longer ago than the freshness limit** (7 days unless changed). That step catches files deleted directly from the server.

The starting point is saved when a full or changes-only scan completes. Everything is read again when there is no starting point, or when the plugin version, own image domains or parts left out have changed in a way that could hide something.

Changes written straight to the database, and custom fields saved without updating the modified date, need a full scan.

### Scheduled scans
There is at most one planned event, and each run plans the next one first. If another scan or repair is active, it tries again every hour. A scheduled scan that stopped with an error continues at the next planned time. Scheduled scans only read. The optional email lists totals and a link, not image or article names.

## Reporting
`Report` builds one filter that the list, the counts and the CSV export share. The export reads in ID order and streams, so memory stays flat. The list never loads a broken or external image: a small preview appears only when another local size exists.

## Places
Each place an image can be stored is a **Field** in `includes/integrations/`. A field reads its value, lists its images, plans exact text changes, and saves. The scanner, repairs, undo and recheck all use the same fields, listed in `Fields`, so a new integration needs one class.

Structured values (JSON and PHP arrays) are changed at the exact characters, and everything else in them stays byte for byte the same.

| Object type | Meaning |
|---|---|
| `post` | Any post type, including products, patterns and style posts |
| `site` | 1 is theme settings, 2 is widgets |
| `file` | A theme or plugin file. Read only |

## Repairs

Every repair follows the same path:

1. **Plan:** reload the live content and find the exact reference again.
2. **Preview:** show before and after, affected items and whether undo is possible.
3. **Confirm:** the administrator approves a stored plan with a fingerprint.
4. **Check:** if the content changed since preview, stop and report a conflict.
5. **Back up:** save the original. If that fails, do not edit.
6. **Apply:** change only the target text or field, then clear the owning plugin's caches.
7. **Verify:** re-read the saved content. If anything else changed, restore it and mark the repair failed.
8. **Recheck** the image, then mark it fixed.

Background repairs run as the administrator who approved them, after checking that their permissions still apply. This avoids the content stripping found in research. If saving would strip content for that user, the item is skipped with an explanation.

Changes to one post are saved together, with one backup. A worker that dies is detected, and its item is not repeated. An item that stops the server three times is marked as failed.

Repairs keep the article's "last modified" date. Normal WordPress save hooks still run, so caches clear, but other plugins that react to saves will also run. The preview says so.

### Thumbnails
WordPress does not notice a thumbnail deleted from disk. We compare the attachment record with the disk and rebuild only missing files, using the exact recorded name and size. Files are written to a temporary name first and never replace an existing file.

### Restore
Uploads go through WordPress media checks, then type, content and path checks. An existing file is never replaced without separate confirmation.

## Frontend protection
Per-image hide and placeholder choices run on the server, from a compact cached map instead of a table query per image.

The site-wide option is separate and off by default. When off, no script, style or query is added. When on, one small local script reacts when an image fails in the visitor's browser: it tries another size of the same image, then the chosen placeholder, then hides it. It stops after a few errors per image. Content is never edited, and nothing is reported back. It needs JavaScript, does not cover CSS backgrounds, and is not added to AMP pages.

## Large-site strategy

| Concern | Approach |
|---|---|
| 100,000+ posts | ID cursors and small pages; no full lists in memory |
| 500,000+ references | Bulk inserts, unique keys, one check per unique image |
| Slow totals | Counters saved with the scan |
| Database growth | Retention limits and small cleanup batches |
| Long cron gaps | Browser and WP-CLI continuation |
| External sites | Off by default, 2 at a time, per-domain limits and cached results |

**Targets to prove in testing, not current results:** peak extra memory under 64 MB, a typical batch under 10 seconds, report pages under 1 second with 500,000 occurrences, and no duplicates after a forced interruption.

## Code layout
As in section 28 of the brief, with one change: integrations contain both the reader and the repair adapter for their source, so its rules live in one place.
