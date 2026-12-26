# Product requirements

The full source of truth is [BRIEF.md](BRIEF.md). This page condenses it.

**Goal:** help a non-technical administrator find broken images, understand the cause, and repair them safely without opening every article.

**Users:** news publishers, agencies, bloggers, businesses and WooCommerce store owners.

**Flow:** Install → Activate → Scan → Review → Preview → Fix → Verify

## Promises
1. Activation changes no content, starts no scan and sends no request.
2. Nothing is edited without preview and confirmation.
3. Uncertain results are never called broken.
4. Every content edit is backed up first.
5. Undo never overwrites newer work.
6. Everything is free: no account, ads, tracking or limits.

## Scope of 1.0
All features in the brief remain in scope: five scan types, reporting, eight repair actions (A to H), bulk actions, undo, integrations, frontend protection, schedules, email, tools and WP-CLI. See [COMPATIBILITY.md](COMPATIBILITY.md) for what can be repaired and what is manual only.

## Not in scope
Recovering files with no remaining copy, editing theme or plugin files, unrestricted SVG uploads, image compression, and general link checking.

## Status model
File condition and administrator decisions are stored separately, so ignoring an image does not erase the fact that it is missing.

- **File condition:** healthy, missing original, missing thumbnail, missing attachment, broken local URL, broken external URL, access denied, timeout, rate limited, server error, invalid image, unverified
- **Decision:** open, ignored, fixed

"Fixed" is set only after a new check passes.

## Success measures
The acceptance criteria in section 34 of the brief, with the measured evidence recorded in [PROGRESS.md](PROGRESS.md).
