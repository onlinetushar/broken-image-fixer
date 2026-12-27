# Contributing

Bug reports and fixes are welcome. For a new feature, please open an issue first.

## Set up
You need PHP 7.4 or newer with GD, Composer, and MariaDB or MySQL. Node.js is needed only to test the ZIP.

```bash
composer install
bin/dev-env.sh start      # a private test database and WordPress in .dev/
vendor/bin/phpunit
WP_MULTISITE=1 vendor/bin/phpunit
vendor/bin/phpcs
bin/dev-env.sh stop
```

The code has no build step. What you edit is what is shipped. See [testing](docs/TESTING.md) for more.

## Rules for changes
- Never change content without a preview, a backup and an undo.
- When something is uncertain, report it as unverified. Never call it broken.
- Escape output, prepare queries, and check permission and nonce for every change.
- Prefix global names with `cobif_`. Follow the WordPress Coding Standards.
- Support WordPress 6.3 and PHP 7.4.
- Add a test for every bug fix.
- Do not add tracking, ads, paid features or new dependencies.
- Use made-up data in tests, never data from a real website.

By contributing, you agree that your work is licensed under GPL-2.0-or-later.
