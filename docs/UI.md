# Proposed admin interface

Location: **Media → Broken Image Fixer**. Native WordPress styling, Dashicons, no external assets.

## Dashboard, before the first scan
```text
Broken Image Fixer
Dashboard | Scan | Broken Images | Fix History | Settings | Tools
-----------------------------------------------------------------
        Find broken images on your site
        Scanning only reads your content. Nothing is changed.
        [ Start Quick Scan ]   Choose scan options
```

## Dashboard, after a scan
```text
[ Images checked ] [ Healthy ] [ Broken ] [ Fixed ]
  "X unique images, used in Y places"

Last scan   date · duration · sources · status
[View results] [Recheck broken images] [Export CSV]

Issues by type              Recent activity
Missing originals       X   (real repair and scan events)
Missing thumbnails      X
External images         X
Unverified              X
```

## Scan
```text
( ) Quick   ( ) Full   ( ) Custom   ( ) Recheck broken   ( ) Changes only
[ ] Check images on other websites   What is shared?
[ Start scan ]

Running: Checking posts
[=========-------]   only shown when the total is known
Items · Images found · Checked · Broken · Time · Speed
[Pause] [Cancel] [Run next batch] [View current results]
You can close this page. The scan continues when WordPress runs scheduled tasks.
```

## Broken Images
```text
[All issues v] [Source v] [Post type v] [Date v] [Domain v] [Search......]
[Bulk actions v] [Apply]

[ ] (no image) photo.jpg   Missing original   Used in 50 places
    Suggested: Restore file        [Fix] [Recheck] [Ignore]
    > Show places
        "Article title"   Post content   [Edit] [View]
```
Missing external images are never loaded for a preview.

## Fix window
1. Choose an action
2. Choose which places
3. Compare before and after
4. See item count, skipped items and whether it can be undone
5. Confirm, with a button naming the action, such as "Replace in 50 places"

## Fix History
Batches with date, person, action and results. Open one to inspect each change, download results, or undo.

## Settings and Tools
As listed in sections 25 and 26 of the brief, with plain descriptions beside each setting.

## Accessibility
- Full keyboard use, visible focus, and focus returned after dialogs close
- Status shown by icon and text, never colour alone
- Progress announced politely, without constant interruptions
- Tables become labelled cards on small screens
- Target: WCAG 2.2 AA, checked automatically and by keyboard
