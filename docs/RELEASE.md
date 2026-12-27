# Releasing

Nothing here runs by itself. Each step that makes something public needs the owner's approval.

## 1. Prepare
1. Set the same version in `broken-image-fixer.php` (twice), `readme.txt` (Stable tag) and `CHANGELOG.md`.
2. Update "Tested up to" only after testing with that WordPress version.
3. Update the translation file: `wp i18n make-pot . languages/broken-image-fixer.pot --exclude=.dev,vendor,tests,dist`
4. Run the checks in [TESTING.md](TESTING.md).
5. Run `bin/build-zip.sh`. It writes the ZIP and its SHA-256 checksum to `dist/`.
6. Test that exact ZIP: `bin/smoke.sh 6.3 7.4` and `bin/smoke.sh 7.2 8.5`, then Plugins → Add Plugin → Upload Plugin on a test site.

## 2. First submission to WordPress.org
1. Log in as `onlinetushar`. Check that the account's email address works, because the review happens by email.
2. Upload the ZIP at <https://wordpress.org/plugins/developers/add/>.
3. **Change the slug straight away.** WordPress.org makes it from the plugin name, so it will suggest `broken-image-fixer-by-online-tushar`. Change it to `broken-image-fixer` on the same page. This is possible **once**, before the review begins, and never after approval. The translations and the plugin folder depend on it.
4. Answer the review emails. Replies go to the same email thread. Do not submit the plugin a second time.

If the reviewers do not allow the short slug, the text domain, main file and folder must be renamed to match the one they give.

### Notes for the reviewers
- The plugin has no service of its own. Requests to other websites are off at first and go only to addresses in the site's own content.
- Those requests use the Requests library that comes with WordPress. A few `curl_setopt` calls inside its official hook keep the connection on the address that was checked, to prevent DNS rebinding.
- `base64_encode` stores a copy of a damaged file as text, so that a repair can be undone.
- `unserialize` never creates plugin or theme objects, because the allowed classes are limited.
- No library is bundled, and no file is minified.

## 3. After approval
WordPress.org gives access to an SVN folder.

| Put | Where |
|---|---|
| The contents of the ZIP's `broken-image-fixer` folder | `trunk/` and `tags/1.0.0/` |
| The PNG files and `icon.svg` from `assets/wordpress-org/` | `assets/`, beside `trunk`, never inside it |

Commit once, with a clear message. SVN is for finished releases only.

## 4. GitHub
The repository is planned as `onlinetushar/broken-image-fixer`. When it is created:
1. Turn on **private vulnerability reporting** in the security settings. [SECURITY.md](../SECURITY.md) relies on it.
2. Check that the workflow "Checks" passes.
3. Make a release named `v1.0.0` with the ZIP and its checksum.
4. Add the address as `Plugin URI` in the next version.
