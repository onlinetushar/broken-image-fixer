# User guide

Open **Media → Broken Image Fixer**. Only administrators can use it.

## 1. Scan
Open **Scan**, choose a type and press **Start scan**.

| Type | Use it for |
|---|---|
| Quick | Published posts, pages and their featured images. A good first look |
| Full | All content, the whole Media Library, theme, widgets and supported plugins |
| Changes only | Regular checks after a Full scan. Much faster |
| Known broken images | Seeing what is still broken |
| Custom | Choosing the places, content types and statuses yourself |

Scanning never changes your site. You can pause, resume or cancel. If you close the page, the scan goes on in the background, more slowly.

## 2. Read the results
**Broken Images** has one row for each image. Use the filters to narrow the list, **Show places** to see where an image is used, and **Export this list as CSV** to share the work.

| Problem | Meaning | Usual fix |
|---|---|---|
| Missing thumbnail | One size is gone, but the original is there | Rebuild it |
| Missing original file | The uploaded file is gone | Restore it from a backup, or replace it |
| Deleted from Media Library | The Media Library entry was deleted | Replace or remove the image |
| Missing file | The address leads to no file | Correct it, restore it or replace it |
| Not a valid image | The file is empty or is not a picture | Restore or replace it |
| Could not be verified | The plugin is not sure | Look at the page yourself |

## 3. Repair
1. Make a full backup of your site if you are about to change many items.
2. Press **Fix** under an image, or select several and use **Bulk actions**.
3. Choose what to do. To change only some places, select them first.
4. Read the **preview**. Nothing has changed yet.
5. Approve it.

Afterwards, clear your page cache if you use one.

A place marked **Edit by hand** cannot be changed safely by the plugin. Use its edit link.

## 4. Undo
Open **Fix History**, choose a repair, and undo all of it or only selected changes. A change is skipped if the article was edited after the repair, so newer work is never overwritten.

Backups are kept for 90 days unless you change this under **Settings**.

## 5. Optional features
All of these are off at first, under **Settings**.

- **Scheduled scans** run daily, weekly, monthly or every few days, and can send an email. They never repair anything.
- **Check other websites** asks other websites whether the images you show from them still exist. They will see your server's IP address.
- **Frontend Protection** hides or replaces images that fail while visitors read your site. It covers the problem up and does not repair it.
- **Other addresses of this site** is for a CDN or an old domain that serves your own files.

## If something goes wrong

| Problem | Try this |
|---|---|
| The scan stops when you close the page | Open **Tools** and run the test of scheduled tasks. The Scan tab shows a command your host can set up |
| Images on your CDN "could not be verified" | Add the CDN address under **Other addresses of this site** |
| A repair was skipped | Open it in Fix History. The reason is next to each item |
| Visitors still see the old picture | Clear the page cache |

When you ask for help, add the text from **Tools → System information**. It holds no passwords, site address or server paths.

See also the [command line](CLI.md) and the [compatibility list and known limits](COMPATIBILITY.md).
