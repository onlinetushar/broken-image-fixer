=== Broken Image Fixer by Online Tushar ===
Contributors: onlinetushar
Tags: broken images, missing images, media library, thumbnails, image repair
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find missing and broken images, see every place they are used, and fix them safely with a preview, a backup and undo.

== Description ==

Pictures go missing after a site move, a restored backup or a Media Library cleanup. This plugin finds them, shows you every article that uses them, and helps you repair them.

It was built for sites with a lot of content. You always scan first. Nothing on your site changes until you have seen a preview and approved it.

= What it finds =

* Missing original files and missing thumbnails, listed separately
* Images whose Media Library entry was deleted
* Damaged or empty image files
* Broken images on other websites, if you turn that check on

It looks in posts, pages and other content types, blocks, galleries, featured images, the Media Library, widgets, theme settings and Additional CSS. It also reads WooCommerce products, Elementor pages and Advanced Custom Fields. Theme and plugin files are checked too, but never changed.

= How you can fix it =

* Replace an image everywhere, or only in the places you choose
* Remove it
* Rebuild a missing thumbnail from the original
* Upload the lost file again, back to its old address
* Hide it from visitors or show a placeholder, without editing your content
* Ignore it

You can fix one image or many at once. Each change to your content is backed up first and can be undone under Fix History. The "last modified" date of your posts stays the same.

= For large sites =

* Scans run in small steps. You can pause, resume or close the browser.
* "Changes only" scans skip what has not changed.
* Scans can run on a schedule and send you a short email. They never repair anything by themselves.
* The `wp bif` commands work with WP-CLI.
* Reports can be exported as CSV or JSON.

= Frontend Protection =

An optional setting hides or replaces images that fail while someone reads your site. It is off at first, and adds nothing to your pages until you turn it on.

= Completely free =

There is no paid version, account, advertising or tracking. The plugin code is not compressed or hidden, so you can read all of it.

= Good to know =

* A lost picture cannot be brought back without a copy of it.
* Some page builder add-ons and unknown custom fields are only listed, with a link so you can edit them yourself.
* Images added only by JavaScript may not be found.
* Elementor and Advanced Custom Fields were tested in their free versions. Their paid versions were not tested.

== External services ==

The plugin has no service of its own and contacts no other website unless you ask it to.

**Checking images on other websites.** This is off at first. If your content shows images stored on other websites, you can turn on "Check other websites" under Settings. A Full or Custom scan, or "Check again", then asks each of those websites whether the image still exists.

* What is sent: the address of the image and, as with any visit, the IP address of your server. Your site's name, cookies, logins and visitor details are not sent.
* When: only during those checks. Scans keep an answer for 7 days unless you change that, and ask again after one day if the problem looked temporary.
* Where: only to the websites already named in your own content. Each one has its own terms and privacy policy.

You can leave out websites, slow the checks down, or turn them off at any time.

== Installation ==

1. In your dashboard, go to Plugins → Add Plugin and search for the plugin, or choose Upload Plugin and select the ZIP file.
2. Activate it. No scan starts by itself.
3. Go to Media → Broken Image Fixer, open the Scan tab and start a scan.
4. Open Broken Images to see the results.

Make a full backup of your site before you repair many images at once.

== Frequently Asked Questions ==

= Does scanning change anything? =

No. A scan only reads your content and files.

= Can I undo a repair? =

Yes. Open Fix History and undo all of a repair or single changes. If an article was edited after the repair, that change is left alone, so your newer work is not lost. Backups are kept for 90 days unless you change this under Settings.

= Can it recover a deleted picture? =

Not without a copy. It can rebuild thumbnails when the original is still there. If you have the picture elsewhere, you can upload it back to the same address.

= Why does an image say "Could not be verified"? =

The plugin could not be sure, so it does not call the image broken. This is common when images are kept on a CDN or cloud storage. If the CDN serves this site's own files, add its address under Settings, "Other addresses of this site".

= Is it safe for a site with 100,000 articles? =

It was tested on a site of that size with a memory limit of 128 MB. How long a scan takes depends on your server.

= I repaired an image, but visitors still see the old page. =

Clear your page cache.

= Does it work on multisite? =

Yes. Each site has its own scans, results and settings.

= What happens when I delete the plugin? =

Your content and repairs stay. The plugin keeps its own records unless you choose under Settings to remove them.

== Screenshots ==

1. The dashboard after a scan.
2. Every broken image, what is wrong and where it is used.
3. One image, with possible matches and all the ways to fix it.
4. The preview. Nothing changes until you approve it.
5. Fix History, where repairs can be undone.
6. Choosing a scan.

== Privacy ==

The plugin collects nothing about you or your visitors and sends nothing to its makers. If you turn on the email about scheduled scans, WordPress sends the totals and a link to the report to the address you enter. Frontend Protection runs in the visitor's browser, sets no cookies and reports nothing back. See "External services" for the optional image check.

== Changelog ==

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release.
