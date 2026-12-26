# Compatibility matrix

**Status: planned for 1.0.** Working today, detection only: Classic Editor content, saved HTML in blocks, inline CSS backgrounds, featured images and the Media Library. Images on other websites are listed but not checked. **Repairs work today** for Classic Editor content, image, gallery, cover and media-text blocks, gallery and caption shortcodes, inline CSS backgrounds, featured images, missing thumbnails and missing original files. The other rows belong to Phase 5.

**Yes** = planned · **Limited** = known formats only · **Manual** = shows the location and an edit link

| Source | Detect | Replace | Remove | Undo |
|---|---|---|---|---|
| Classic Editor content | Yes | Yes | Yes | Yes |
| Gutenberg image, gallery, cover, media-text | Yes | Yes | Yes | Yes |
| Other blocks | Yes, in saved HTML | Limited | Manual | Yes |
| Dynamic third-party blocks | Limited | Manual | Manual | No edit made |
| Synced patterns, templates, template parts | Yes, if saved in the database | Yes | Yes | Yes |
| Template files inside a theme | Yes | Manual | Manual | No edit made |
| Navigation content | Yes | Limited | Manual | Yes |
| Featured images | Yes | Yes | Yes | Yes |
| Media Library originals | Yes | Restore from upload | Not applicable | Limited |
| Media Library thumbnails | Yes | Regenerate | Not applicable | Limited |
| WooCommerce images and galleries | Yes | Yes | Yes | Yes |
| WooCommerce variations | Yes | Yes | Yes | Yes |
| WooCommerce descriptions | Yes | Yes | Yes | Yes |
| Elementor image, gallery, background | Yes | Yes | Limited | Yes |
| Elementor add-on widgets | Limited | Manual | Manual | No edit made |
| ACF image and gallery fields | Yes | Yes | Yes | Yes |
| ACF nested fields | Yes | Limited | Limited | Yes |
| Other custom fields | Limited: plain URLs or chosen keys | Manual | Manual | No edit made |
| Block, image and text widgets | Yes | Yes | Limited | Yes |
| Other widgets | Limited | Manual | Manual | No edit made |
| Logo, header and background settings | Yes | Yes | Yes | Yes |
| Other theme settings | Limited | Manual | Manual | No edit made |
| Additional CSS | Yes | Yes | Manual | Yes |
| Inline CSS backgrounds | Yes | Yes | Yes | Yes |
| Theme and plugin stylesheets | Yes, local files | Manual | Manual | No edit made |
| External image URLs | Optional | Same as its source | Same as its source | Same as its source |

## Formats
JPG, PNG, GIF, WebP and AVIF are detected. Checking AVIF or WebP contents, or rebuilding thumbnails, depends on the server's image library. SVG references are detected, but SVG uploads are never enabled.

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
12. Elementor, WooCommerce and ACF PRO versions still need choosing and testing. ACF gallery tests need a valid ACF PRO copy.
