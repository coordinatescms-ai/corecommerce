# CoreCommerce

A lightweight, fast, open-source framework written in pure PHP for building scalable, multilingual, multi-currency online shops without unnecessary dependencies.

Website: https://corecommerce.website — runs on the very same kernel

Source code: https://github.com/coordinatescms-ai/corecommerce

Recommended plugins: https://corecommerce.website/categories/plugins

Documentation: [docs/](docs/README.md)

## Features

- Pure PHP 8.1+ with no framework dependencies; all new code uses `declare(strict_types=1)` (older files are converted as they are edited)
- ORM with nested transactions and a column-name whitelist (`ColumnValidator`)
- Automatic route loading, hooks as a separate service
- Twig templates and a precompiled Tailwind CSS build (Node.js is **not** needed to run the shop)
- Multilingual (English, Ukrainian, German); no hardcoded texts, everything lives in translation files
- Not tied to any country: multi-currency, tax classes, configurable delivery and payment methods
- Plugin and module systems (a module knows the core, the core does not know the module) and themes
- Rules engine for the checkout process
- Product import and export in CSV: photos, attributes, option variants, additional categories and translations; large catalogues load photos in the background
- Profit report: purchase cost (weighted average), gross and net profit, expenses, returns, CSV export
- Security: authentication, CSRF protection, admin guard, strict Content-Security-Policy
- Mail: SMTP, a log file for development, and the Brevo and SendGrid HTTP APIs (Mailer module); optional Redis cache
- Signed updates and a built-in cron scheduler managed from the admin panel
- Logging

## Screenshots

<table>
  <tr>
    <td align="center" width="50%">
      <a href="docs/images/storefront.png">
        <img src="docs/images/storefront.png" alt="CoreCommerce Storefront" width="100%" />
      </a>
      <br />
      <sub><b>Storefront</b> — Clean responsive storefront with multi-language & multi-currency support</sub>
    </td>
    <td align="center" width="50%">
      <a href="docs/images/admin.png">
        <img src="docs/images/admin.png" alt="CoreCommerce Admin Panel" width="100%" />
      </a>
      <br />
      <sub><b>Admin Panel</b> — Built-in management for orders, catalog, plugins, and cron tasks</sub>
    </td>
  </tr>
</table>

## Requirements

- PHP 8.1 or newer with the extensions `pdo_mysql`, `mbstring`, `json`, `gd` (with WebP support), `curl`, `zip`, `sodium` and `openssl`
- Recommended: `intl` (better URL slugs for non-Latin names), `redis` (only if you use the Redis driver)
- MySQL 8.0+ or MariaDB 10.5+
- Composer
- Apache (with `mod_rewrite`) or Nginx; the document root must be the `public/` folder

## Installation

1. Get the code and install the dependencies:

```bash
composer install --no-dev
```

2. Create the settings file and the application key:

```bash
cp .env.example .env
php bin/console key:generate
```

3. Set the database connection in `.env`:

```env
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=corecommerce
DB_USERNAME=root
DB_PASSWORD=your_password
```

4. Create an empty database (`utf8mb4`) and import **one** of the two files:

| File | What you get |
| --- | --- |
| `database/schema.sql` | A clean, empty shop |
| `database/corecommerce.sql` | The same structure plus demo products, categories, attributes, options and placeholder pictures |

If you use `DB_PREFIX`, add the prefix to every table name in the file before importing.

5. Point the web server to the `public/` folder and open the site. The **first registered user becomes the administrator**.

6. Set up the scheduler (see below).

## Mail

Configure mail in `.env`. With `MAIL_MAILER=log` (the default in `.env.example`) messages are written to `storage/logs/mail.log` instead of being sent.

```env
MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=your_username
MAIL_PASSWORD=your_password
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=noreply@example.com
MAIL_FROM_NAME="CoreCommerce"
```

## Redis (optional)

```env
CACHE_DRIVER=redis

REDIS_HOST=127.0.0.1
REDIS_PASSWORD=
REDIS_PORT=6379
```

If Redis is unreachable, the shop falls back to the file cache.

## Cron

The operating system runs **one file** every minute: `cron_manager.php`. It reads the `cron_tasks` table and runs the tasks that are due. Schedules are managed in the admin panel (no crontab edits).

Linux (`crontab -e`):

```
* * * * * php /path/to/project/cron_manager.php
```

Windows: use Task Scheduler, repeat every minute, with the command `php.exe "C:\path\to\project\cron_manager.php"`.

How it works:

- Every task is a separate PHP process started from `scripts/cron/<code>.php` (`queue_work`, `delivery_track`, `delivery_sync`, `cart_prune`, ...). A script can be run by hand for testing.
- Your own task: in the admin panel open **Cron tasks**, add a task, choose a script from `scripts/cron` (put your own `.php` file there, see `scripts/cron/example_params.php`) and optional JSON parameters. Scripts read them with `\App\Cron\ScriptRunner::params()`. Only files from `scripts/cron` can be run.
- Only one manager runs at a time (database lock). Missed runs are not made up: a due task runs once and the next run is counted from now.
- All dates in the `cron_*` tables are stored in UTC; schedules are read in the shop time zone.
- `bin/console` runs the same tasks by hand, for example `php bin/console queue:work`.
- A plugin registers its own task in `boot()` with an object that implements `App\Cron\CronTaskInterface` in `App\Cron\CronRegistry`.

## Project structure

```
project/
├── public/            # Web root: index.php, .htaccess, assets/, uploads/
├── src/               # Application code
│   ├── Controllers/
│   ├── Services/
│   ├── Models/
│   ├── Admin/
│   └── lang/          # Translation files (en, uk, de)
├── packages/framework # Framework package (also installed to vendor/ by Composer)
├── modules/           # Modules
├── plugins/           # Plugins
├── themes/            # Themes (default, modern, minimal)
├── docs/              # Documentation
├── database/          # schema.sql, corecommerce.sql, migrations/
├── bin/               # console, release
├── scripts/           # Cron scripts and audit tools
├── tests/
├── storage/           # Logs, cache, sessions (not committed)
├── .env.example
├── composer.json
└── config.php
```

## Plugins

The core ships without plugins and works fully without them. A plugin is a folder in `plugins/` with a `plugin.json` and a `plugin.php`. Plugins are switched on and off in the admin panel; the tables of a plugin are created when it is switched on.

## Themes

A theme is a folder in `themes/` with a `theme.json`, `views/` (Twig) and `assets/`. To rebuild the stylesheet after adding Tailwind classes to templates:

```bash
npm install
npm run build:css
```

## Updates

The shop checks for signed update packages (Ed25519). To build a package, use `php bin/release`.

## Development

Tests are plain PHP scripts; one runner starts them all, each in its own process:

```bash
php tests/run_all.php            # tests that need no database
php tests/run_all.php --db       # plus the tests that use the database from .env
php tests/run_all.php --only=paypal --verbose
```

The `--db` tests make their own rows and remove them at the end, but use a development or test database, never a live shop. To prepare one:

```bash
mysql -u root -p corecommerce_test < database/corecommerce.sql
php tests/Support/enable_plugins.php    # creates the tables of the installed plugins
```

GitHub Actions (`.github/workflows/ci.yml`) does exactly this on PHP 8.1 and 8.3 with MySQL 8, after checking the syntax of every PHP file and importing both SQL files. Tests of plugins that are not installed are skipped.

## Security

Please report vulnerabilities privately, see [SECURITY.md](SECURITY.md).

## License

[MIT](LICENSE)
