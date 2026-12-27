=== Broken Image Fixer ===
Tags: broken images, missing images, media library, thumbnails
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find broken and missing images across your site, see where they are used, and repair them safely.

== Description ==

This plugin is in development and has not been released. It can scan content, featured images, the Media Library, WooCommerce, Elementor, Advanced Custom Fields, widgets and theme settings, list broken images with every place they are used, and repair them. Every repair shows a preview first, keeps a backup and can be undone.

Scans can also run on a schedule, with an optional email. Scheduled scans never change anything. Optional Frontend Protection hides or replaces images that fail to load for visitors. Large sites can use the `wp bif` commands of WP-CLI.

== Privacy ==

The plugin has no tracking, advertising or account. By default it contacts no other website.

An administrator can turn on "Check other websites" under Settings. A full or custom scan, or "Check again", then asks each website whose images your site shows whether those images still exist. That website receives the address of the image and the IP address of your server, as with any visitor. No cookies, logins, site address or personal data are sent. You can exclude domains, limit the speed and turn it off at any time. There is no central service: requests go only to the websites already named in your own content.

If you turn on the email about scheduled scans, WordPress sends totals and a link to the report to the address you choose. Frontend Protection runs in the visitor's browser, sets no cookies and reports nothing back.

== Changelog ==

= 1.0.0 =
* In development.
