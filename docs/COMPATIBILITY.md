# Compatibility matrix

**Status: built and tested in Phase 5**, except where the last column says otherwise.

**Yes** = works · **Limited** = known formats only · **Manual** = shows the location and an edit link

Real plugins used: Elementor 4.4.4 (free), WooCommerce 11.4.1 and Advanced Custom Fields 6.8.13.1 (free), on WordPress 7.2 and PHP 8.6.1.

| Source | Detect | Replace | Remove | Undo | Tested |
|---|---|---|---|---|---|
| Classic Editor content | Yes | Yes | Yes | Yes | Yes |
| Gutenberg image, gallery, cover, media-text | Yes | Yes | Yes | Yes | Yes, in the real editor |
| Other blocks | Yes, in saved HTML | Limited | Manual | Yes | Yes |
| Dynamic third-party blocks | Limited | Manual | Manual | No edit made | Yes, with a made-up block |
| Synced patterns, templates, template parts | Yes, if saved in the database | Yes | Yes | Yes | Patterns yes; the others use the same code and were not tried separately |
| Template files inside a theme | Yes | Manual | Manual | No edit made | Yes |
| Navigation content | Yes | Limited | Manual | Yes | Not tried separately |
| Featured images | Yes | Yes | Yes | Yes | Yes |
| Media Library originals | Yes | Restore from upload | Not applicable | Limited | Yes |
| Media Library thumbnails | Yes | Regenerate | Not applicable | Limited | Yes, with GD, including WebP and AVIF. **Imagick not tested** |
| WooCommerce images and galleries | Yes | Yes | Yes | Yes | Yes, real plugin |
| WooCommerce variations | Yes | Yes | Yes | Yes | Yes, real plugin |
| WooCommerce descriptions | Yes | Yes | Yes | Yes | Yes, real plugin |
| Elementor image, gallery, background | Yes | Yes | Limited | Yes | Yes, real free plugin. **Elementor Pro not tested** |
| Elementor add-on widgets | Limited | Manual | Manual | No edit made | Yes, with a made-up widget |
| ACF image and gallery fields | Yes | Yes | Yes | Yes | Image: real plugin. **Gallery: stored format only, ACF PRO not tested** |
| ACF nested fields | Yes | Limited | Limited | Yes | Group: real plugin. **Repeater: stored format only, ACF PRO not tested** |
| Other custom fields | Limited: plain URLs or chosen keys | Manual | Manual | No edit made | Yes |
| Block, image and text widgets | Yes | Yes | Limited | Yes | Yes |
| Other widgets | Limited | Manual | Manual | No edit made | Yes, with a made-up widget |
| Logo, header and background settings | Yes | Yes | Yes | Yes | Yes |
| Other theme settings | Limited | Manual | Manual | No edit made | Yes |
| Additional CSS | Yes | Yes | Manual | Yes | Yes |
| Inline CSS backgrounds | Yes | Yes | Yes | Yes | Yes |
| Theme and plugin stylesheets | Yes, local files | Manual | Manual | No edit made | Yes |
| External image URLs | Optional | Same as its source | Same as its source | Same as its source | Yes |

## Formats
JPG, PNG, GIF, WebP and AVIF are detected. Checking AVIF or WebP contents, or rebuilding thumbnails, depends on the server's image library. SVG references are detected, but SVG uploads are never enabled.

## Servers and browsers

| Part | Tested | Not tested |
|---|---|---|
| WordPress | 6.3.15 and 7.2, single site and multisite | Versions in between |
| PHP | 7.4.33, 8.5.13 and 8.6.1 | Versions in between |
| Database | MariaDB 13.1.2 and MySQL 8.4.8; SQLite for the release ZIP | Older versions |
| Browsers | Chrome 159, Firefox 162, WebKit 27.2 | The Safari app, real phones |

## Known limitations
1. A deleted original cannot be recovered without another copy.
2. Images added only by JavaScript or built by custom PHP may not be found.
3. Shortcodes are not run during scans. Images inside unknown ones may be missed.
4. Offloaded or CDN media may show "unverified".
5. Some external servers block automated checks, so their images may stay unverified.
6. Undo is refused when content changed after the repair.
7. File restoration has limited undo: files the plugin created can be removed if unchanged. An approved overwrite is reversible only while its backup exists.
8. Hide and placeholder choices apply to post content, widgets, featured images and Media Library images shown by the theme. Images that a theme prints by itself are not covered. A page cache must be cleared.
9. WP-Cron needs site visits or a real server cron.
10. Saving a post may trigger other plugins, such as social sharing or notifications.
11. On multisite, some site administrators cannot save certain HTML. Those repairs are skipped.
12. Elementor's global classes, ACF options pages, and images on categories or user profiles are not scanned.
13. Unknown blocks, widgets and theme settings that store only an image's ID cannot be recognised.
14. Elementor also keeps a plain copy of each page in the normal content field. Both are repaired and both appear in the results.
15. Images on other websites are asked about slowly on purpose. A thousand images on one website take about 17 minutes at the default speed.
16. Parts of the site left out under Settings keep their old results until they are scanned again.
17. Frontend Protection needs JavaScript, does not cover CSS backgrounds, and is not added to AMP pages. A page cache must be cleared after changing it.
18. Changes-only scans miss changes written straight to the database, and custom fields saved without updating the modified date. Run a full scan now and then.
19. If uploads use a different web address, such as a CDN, missing files show as "unverified" until that address is added under Settings, "Other addresses of this site".
20. An article holding a very large number of unclosed `[gallery` codes is slow to read: about 6 seconds for one megabyte.
