# Changelog

All notable changes to this project are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [1.0.0] - 2026-12-03

First public release.

### Added
- Pure PHP 8.1+ framework and shop application, MySQL 8 / MariaDB 10.5+.
- ORM with nested transactions, column-name whitelist validation, route auto-loading, hooks as a separate service.
- Catalog: categories, brands, products with attributes, option variants (SKU, stock, price deltas), faceted filters, search, comparison, wishlist.
- Checkout driven by a rules engine; delivery and payment methods; tax classes; multi-currency prices; partial refunds.
- Multilingual storefront and admin panel (English, Ukrainian, German); no hardcoded texts, everything lives in translation files.
- Languages are folders (`src/lang/<code>/`): a language pack is unpacked, with no entry in `config.php`; a text missing in a language is shown in English.
- Language packs can be uploaded as a ZIP in Settings, General, Localization; the archive is checked (plain translation files only) before anything is written.
- Paid plugins: license term of one year of updates, optional grace period (`license_grace_days`) after which the plugin stops until a new key is entered.
- Twig templates with a precompiled Tailwind CSS build (no Node.js needed to run the shop), theme system (`default`, `modern`), strict Content-Security-Policy with nonces.
- Security: authentication, CSRF protection, admin guard, login monitoring, rate limiting, secrets encrypted with a key derived from `APP_KEY`.
- Plugin and module system (a module knows the core, the core does not know the module).
- Signed update system (Ed25519) with `bin/release` for building update packages.
- Cron scheduler (`cron_manager.php`) driven from the admin panel, Redis cache/queue support, mail drivers (SMTP, Mailgun, SES, Sendmail).
- Two installation files: `database/schema.sql` (empty shop) and `database/corecommerce.sql` (demo products, categories, attributes, options and placeholder pictures).
- A short error page (HTTP 503, in the visitor's language) instead of a blank 500 when the database cannot be reached; details stay in `storage/logs/php-errors.log`.
- `php bin/console key:generate` creates `APP_KEY`.
- Test runner `php tests/run_all.php` and a GitHub Actions workflow (syntax check, both SQL files, tests on PHP 8.1 and 8.3).

[1.0.0]: https://github.com/coordinatescms-ai/corecommerce/releases/tag/v1.0.0
