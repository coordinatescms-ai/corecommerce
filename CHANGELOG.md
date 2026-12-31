# Changelog

All notable changes to this project are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.2.0] - 2026-12-31

### Added
- CSV export of products in the import format (button on the Products page, follows the search and the category filter); a large catalogue is downloaded as a ZIP of files. Importing the file back changes nothing.
- Sitemap: the catalog page `/categories`.
- CSV import of products with options: one row per SKU, columns `group` and `opt_<code>`; base price and surcharges are computed from the SKU prices.
- CSV import: product attributes in the columns `attr_<code>`; new list values are created and shown by the check.
- Additional categories of a product (product form and the CSV column `extra_categories`): the product is listed, filtered, searched and counted in them too. New table `product_categories` (migration `2026_12_30_000001`).
- CSV import: photos are loaded by cron in the background, so the tab may be closed; the Products page shows the progress and the photos that failed. Without cron the page loads them itself, as before. A new file may be imported meanwhile.

### Fixed
- CSV import: a photo that stopped the PHP process (time or memory limit) is no longer retried for ever.

### Upgrade notes
- The update button runs the database migration and clears the caches. A shop updated with git runs `php bin/console migrate`.
- Loading photos in the background needs a working cron (`cron_manager.php` every minute).

## [1.1.0] - 2026-12-27

### Added
- Profit report (admin panel, **Profit**): net revenue, cost of goods, gross profit, margin and net profit, comparison with the previous period, chart by day or month, most profitable and loss-making products, CSV export. See `docs/profit.md`.
- Purchase cost of goods: a weighted average entered when goods are received, in the product form or with the `cost` column of the CSV import. It is fixed in the order when the order is shipped and is never shown to buyers.
- Operating expenses (**Profit → Expenses**).
- **Mark as paid** in the order window for cash on delivery and bank transfer, with removal of a wrong mark.
- Stock movement journal: filter by date and optional cleanup of records older than 12, 24 or 36 months (off by default), with the scheduled task `stock_journal_prune`.
- For plugins: the events `payment.paid` and `payment.unpaid`, the accounting events `payment` and `payment_cancelled`, and `ProfitReportService::order()` with the figures of one order.
- Migrations `2026_12_26_000001_create_profit_tables` and `2026_12_27_000001_add_stock_journal_prune_task` (also in `database/schema.sql` and `database/corecommerce.sql`).

### Fixed
- The text under paginated lists showed a wrong number of pages ("Page 1 of 1s"): a placeholder with a short name replaced the start of a longer one.

### Upgrade notes
- The update button runs the database migrations and clears the caches. A shop updated with git runs `php bin/console migrate`.
- Orders shipped before this version have no purchase cost and are left out of the profit.

## [1.0.3] - 2026-12-24

### Added
- Translations of the catalogue: products, categories, brands, attribute groups, attributes and attribute values can be written in every enabled language; a field without a translation is shown in the main (default) language. See `docs/i18n.md`.
- Translations of content pages, delivery and payment methods, and own banner pictures per language.
- Addresses per language (`/de/...`) with `hreflang`, language-aware canonical address and sitemap.
- Tables `*_translations` (migrations `2026_12_20_000001_create_translation_tables` and `2026_12_23_000001_create_content_translation_tables`; also in `database/schema.sql` and `database/corecommerce.sql`).
- The storefront (catalogue, product page, filters, comparison, cart, checkout, SEO) and the search use the visitor's language. Orders keep product names in the main language.
- CSV import: translation columns (`name_de`, `description_de`, `meta_title_de`, `meta_description_de`) and the main-language columns `meta_title`, `meta_description`.
- `FeedCatalogReader::withLocale()` for price-list feeds in another language.
- Tests of the translations and of the completeness of the language files.
- Products page of the admin panel: choose 20, 50, 100 or 200 products per page and filter by category.
- The update package now brings the theme `minimal` to installed shops.

### Changed
- `public/index.php` only starts the application; the steps of a request are classes in `src/Bootstrap/`. Routes are matched before the theme is prepared, page variables are loaded when a template uses them, and a missing file (`/favicon.ico`) gets a short 404.

### Upgrade notes
- Run the database migrations after the update.
- Generate the sitemap again after the update.
- Set the default language of the shop to the language your catalogue is written in before adding translations.

## [1.0.2] - 2026-12-19

### Added
- Theme `minimal`: a light storefront theme with a two-row header (optional background image), new product cards, configurable product columns, colours, fonts, corner radius and an orderable home page (nine block positions). Everything is set in the theme settings. It is installed from the archive `minimal-theme.zip` (Admin, Themes, upload) and is part of a new installation.
- `themes/minimal/` is now a folder owned by the core (`UpdatePaths::ZONES`), so later update packages can update the theme. This release package does not contain the theme itself: an installed shop receives the theme as an archive.
- Test `tests/Themes/minimal_theme.php` (manifest, setting validation, translations in all languages, templates).

### Fixed
- Update check from the local folder (`storage/local_updates`) skipped packages whose `manifest.json` is larger than 256 KB; the limit is now 2 MB.
- When an update fails to write or delete a file, the log `storage/logs/update-failure.log` now names the file and the reason PHP gave.
- `docs/themes.md` no longer says that a theme can ship its own translation files (it cannot yet).

## [1.0.1] - 2026-12-18

### Added
- Product import from CSV (Products page in the admin panel): create and update products by SKU, a dry-run check before anything is written, progress bar, resume after closing the page, downloadable error report, CSV template. Photos from `https://` addresses or from the folder `storage/import_images/`. Documentation: `docs/product-import.md`.
- Tables `product_imports`, `product_import_issues` and `product_import_images` (migrations `2026_12_17_000001` and `2026_12_17_000002`; also in `database/schema.sql` and `database/corecommerce.sql`).
- `ProductService::save()` options `validate_only`, `keep_attributes` and `brand_pending`.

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

[1.1.0]: https://github.com/coordinatescms-ai/corecommerce/releases/tag/v1.1.0
[1.0.3]: https://github.com/coordinatescms-ai/corecommerce/releases/tag/v1.0.3
[1.0.2]: https://github.com/coordinatescms-ai/corecommerce/releases/tag/v1.0.2
[1.0.1]: https://github.com/coordinatescms-ai/corecommerce/releases/tag/v1.0.1
[1.0.0]: https://github.com/coordinatescms-ai/corecommerce/releases/tag/v1.0.0
