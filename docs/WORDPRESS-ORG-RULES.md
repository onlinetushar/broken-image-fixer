# WordPress.org rules

Checked on 27 December 2026 against the [18 plugin guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/) and the [common review problems](https://developer.wordpress.org/plugins/wordpress-org/common-issues/). This is our own check. The review team decides.

| # | Rule | How the plugin meets it |
|---|---|---|
| 1 | GPL-compatible | GPL-2.0-or-later. All code and artwork made for this plugin |
| 2 | Responsible for all files | No bundled libraries |
| 3 | Stable version in the directory | Release steps are in [RELEASE.md](RELEASE.md) |
| 4 | Readable code | Nothing is minified or built |
| 5 | No trialware | Everything is free and unlocked |
| 6 | Services documented | No service of its own |
| 7 | No tracking without consent | No tracking. Checks of other websites are off at first and explained in the readme and in Settings |
| 8 | No outside code | All scripts and styles are local |
| 9 | Honest and legal | No false claims. Limits are listed in the readme |
| 10 | No credit links on the public site | None |
| 11 | No taking over the dashboard | Messages appear only on the plugin's own screen |
| 12 | No spam in the readme | 5 tags, no competitor names, no affiliate links |
| 13 | Use WordPress's own libraries | Yes, including its request library |
| 14 | Few, finished SVN commits | One commit per release |
| 15 | New version number each time | 1.0.0 everywhere |
| 16 | Complete plugin | Yes, version 1.0.0 is finished |
| 17 | Trademarks | Name starts with plain words. WooCommerce, Elementor and Advanced Custom Fields are mentioned only as supported plugins |
| 18 | The team may change rules | Check the rules again before submitting |

**Name:** see [DECISIONS.md](DECISIONS.md). **Changed during this check:** three places that passed a whole form to one function now read only the fields they need.
