<img src="assets/wordpress-org/icon.svg" width="96" height="96" alt="">

# Broken Image Fixer by Online Tushar

A free WordPress plugin that finds missing and broken images, shows every place they are used, and repairs them with a preview, a backup and undo.

**Status: version 1.0.0 is ready for release but not yet published.**

![Broken Images report](assets/wordpress-org/screenshot-2.png)

## What it does

- Scans posts, pages, blocks, featured images, the Media Library, widgets, theme settings, WooCommerce, Elementor and Advanced Custom Fields
- Tells a missing thumbnail from a missing original
- Replaces, removes, rebuilds, restores, hides or ignores images, one by one or in bulk
- Shows a preview before every repair, keeps a backup and can undo it
- Handles large sites in small steps that can be paused and resumed
- Offers scheduled scans, WP-CLI commands, CSV and JSON reports, and optional Frontend Protection

No account, tracking, ads or paid version.

## Install

Requires WordPress 6.3+ and PHP 7.4+.

1. Get `broken-image-fixer-1.0.0.zip`, or build it with `bin/build-zip.sh`.
2. In WordPress, go to **Plugins → Add Plugin → Upload Plugin**, choose the ZIP and activate it.
3. Go to **Media → Broken Image Fixer** and start a scan.

## Documents

| For users | For developers |
|---|---|
| [User guide](docs/USER-GUIDE.md) | [Contributing and setup](CONTRIBUTING.md) |
| [Command line](docs/CLI.md) | [Testing](docs/TESTING.md) |
| [Compatibility and known limits](docs/COMPATIBILITY.md) | [Architecture](docs/ARCHITECTURE.md) |
| [Changelog](CHANGELOG.md) | [Releasing](docs/RELEASE.md) |
| [Reporting a security problem](SECURITY.md) | [Security design](docs/SECURITY.md) |

## Makers

Made by [Online Tushar](https://onlinetushar.com/) at [ContentOcean Infotech Private Limited](https://contentocean.in/).

License: [GPL-2.0-or-later](LICENSE)
