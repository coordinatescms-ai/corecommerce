# Installation

## Requirements

- PHP 8.1 or newer with the extensions `pdo_mysql`, `mbstring`, `json`, `gd` (with WebP support), `curl`, `zip`, `sodium` and `openssl`
- Recommended: `intl` (better URL slugs for non-Latin names); `redis` only if you use the Redis driver
- MySQL 8.0+ or MariaDB 10.5+
- Apache with `mod_rewrite`, or Nginx
- Composer, only if you install from the source repository. The release archive already contains `vendor/`.

## 1. Get the code

**From a release archive** (no Composer needed): download `corecommerce-<version>.zip` from the Releases page of the repository and unpack it.

**From the source repository:**

```bash
git clone https://github.com/coordinatescms-ai/corecommerce.git
cd corecommerce
composer install --no-dev --optimize-autoloader
```

## 2. Create the settings file

```bash
cp .env.example .env
php bin/console key:generate
```

`key:generate` writes a random `APP_KEY` into `.env`. It refuses to overwrite an existing key unless you add `--force`.

`APP_KEY` protects what the shop stores in the database (the SMTP password, payment keys) and signs payment return links. It must be at least 16 characters. **Never change it on a working shop:** the saved secrets would become unreadable.

No shell access (shared hosting)? Rename `.env.example` to `.env` and write any long random string (32 or more characters) after `APP_KEY=`, for example one made by a password manager.

## 3. Create the database

Create an empty database with the `utf8mb4` character set and put its settings into `.env`:

```env
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=corecommerce
DB_USERNAME=your_user
DB_PASSWORD=your_password
```

Use the host and the port that your hosting shows for the database: on some hosts the database is not on `localhost:3306`. Leave `DB_PREFIX=` empty unless you want a prefix on table names. If you use a prefix, add it to every table name in the SQL file before importing.

Import **one** of the two files (with phpMyAdmin, or `mysql -u user -p database < file.sql`):

| File | What you get |
| --- | --- |
| `database/schema.sql` | A clean, empty shop |
| `database/corecommerce.sql` | The same structure plus demo products, categories, attributes, options and placeholder pictures |

Both files are complete installs: do not import both into the same database.

## 4. Point the web server to `public/`

The document root must be the **`public/`** folder, never the project root. The files `.env`, `storage/`, `src/` and `vendor/` must not be reachable from the web.

**Apache.** `public/.htaccess` is included and sends every request that is not a file to `index.php`. `mod_rewrite` must be enabled and `AllowOverride` must allow the file.

**Nginx** (example, adjust the socket and paths):

```nginx
server {
    listen 80;
    server_name shop.example.com;
    root /var/www/corecommerce/public;
    index index.php;

    location / {
        try_files $uri /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }
}
```

## 5. File permissions

PHP must be able to write to `storage/` (logs, cache, sessions, backups, update files) and to `public/uploads/` (pictures that you upload in the admin panel).

## 6. Open the site and create the administrator

Open the site and register. **The first registered user becomes the administrator.** Do this yourself right after the installation, before anyone else can.

## 7. Set up the scheduler

The operating system runs one file every minute, `cron_manager.php`; it starts the shop's background tasks (queue, update check, cleanups). See [Cron and queue](cron-and-queue.md). Without it the shop works, but background jobs do not run.

## Before going live

- `APP_ENV=production` and `APP_DEBUG=false`
- `APP_URL` is the real address of the shop, with `https://`
- HTTPS is enabled. The admin panel has HTTPS redirect, HSTS and Content-Security-Policy settings.
- Mail is set up (see [Configuration](configuration.md#mail))
- A backup of the database and of `.env` exists. Keep `.env` safe: it holds `APP_KEY`.

## Troubleshooting

| Symptom | Cause and fix |
| --- | --- |
| Page "Cannot connect to the database" (HTTP 503) | Wrong `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` or `DB_PASSWORD` in `.env`, or the database server is down. With `APP_DEBUG=true` the page also shows the reason. |
| Blank page or HTTP 500 | Read `storage/logs/php-errors.log`; it has the error and the place in the code. |
| Everything except the home page gives 404 | `mod_rewrite` is off or `.htaccess` is ignored (Apache), or `try_files` is missing (Nginx). |
| Uploaded pictures are not saved | `public/uploads/` is not writable by PHP. |
| Saved SMTP or payment keys "cannot be read" | `APP_KEY` was changed or is empty. Restore the old key. |
