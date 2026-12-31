# Roadmap

This file describes where CoreCommerce is going. It is a direction, not a promise: there are no release dates, items can change order or be dropped, and anything not listed here is not planned.

Want to help or suggest something? Open an issue on GitHub. Security problems: see `SECURITY.md`.

## Released: 1.0.1

- **Product import from CSV with photos.** Create and update products by SKU from a CSV file (prices, stock, categories, brands, dimensions, descriptions) with a dry-run check, a progress bar and a downloadable error report; photos from `https://` addresses or from a folder on the server. See `docs/product-import.md`.

## Released: 1.0.0

Catalog with attributes and option variants, checkout driven by a rules engine, tax classes and manual tax rates, multi-currency prices, delivery and payment through plugins, warehouse stock, orders and customers (CRM), analytics, cron scheduler, queue, Mailer module (SMTP, Brevo, SendGrid, templates, newsletters), signed one-click updates, themes, plugins and modules, English / Ukrainian / German, language packs added without editing `config.php`.

## Released: 1.0.3

- **Translations of the catalogue.** Product names and descriptions, categories, brands, attributes, content pages, delivery and payment methods are translatable per language, banners can have pictures per language; storefront, search, CSV import and feeds support it. Every language has its own addresses. See `docs/i18n.md`.

## Released: 1.1.0

- **Profit report.** Purchase cost of goods, gross and net profit, expenses, returns and refunds, CSV export; "Mark as paid" for money taken outside the shop; cleanup of the stock journal. See `docs/profit.md`.

## Released: 1.0.2

- **Theme `minimal`**, a light storefront theme with configurable colours, fonts and home page.

## Released: 1.2.0

- **Import and export.** Export of products to CSV in the same format as the import; import of product attributes, option variants and additional categories; photos of an import loaded in the background by cron. See `docs/product-import.md`.
- **Additional categories.** A product can be listed in several categories.

## Next

- **Updates.** A button in the admin panel to restore the database from the backup that every update makes (today the files are rolled back automatically and the backup is kept for a manual restore). Automated tests for the update installer.
- **Queue.** A Redis driver for the job queue (the cache already supports Redis).
- **Delivery.** Converting carrier rates into the shop currency; printing waybills for the customer.
- **Customer accounts.** More address books and customer groups in the CRM.

## Later

- **Mailer.** Segments of subscribers by source; more transactional letter types.
- **Security.** A stricter default password policy; removing `style` attributes so the Content-Security-Policy no longer needs inline styles.
- **Translations.** Translated slugs; more ready-made language packs; plugin texts in more languages.
- **Testing on live services.** Several integrations were tested against recorded responses and sandboxes only; real-account verification is welcome and reports are valuable.

## Always

- No country is assumed: no fixed currency, address layout or tax name.
- No hardcoded texts: every string lives in the translation files.
- Security fixes and compatibility with current PHP releases.
