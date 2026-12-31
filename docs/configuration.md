# Configuration

The shop reads its settings from the `.env` file in the project root (copy `.env.example`). Values that depend on the shop itself (languages, currencies, delivery, payment, mail, appearance) are saved in the database and edited in the admin panel. The `.env` file holds what must exist before the database can be used, and what differs between servers.

After changing `.env`, reload the page: nothing needs to be cleared or rebuilt.

## Application

| Variable | Default | Meaning |
| --- | --- | --- |
| `APP_NAME` | `CoreCommerce` | Name used where the shop has no name set |
| `APP_ENV` | `production` | `production` for a live shop |
| `APP_DEBUG` | `false` | `true` shows error details on the error page. Only on a development machine. Errors are always written to `storage/logs`. |
| `APP_URL` | `http://localhost` | The real address of the shop |
| `APP_LOCALE` | `en` | Default language when nothing else is chosen |
| `APP_TIMEZONE` | `UTC` | Time zone for schedules and dates shown to people |
| `APP_CURRENCY` | `USD` | Default currency code |
| `APP_KEY` | empty | Secret for encrypted settings and signed links. See [Installation](installation.md#2-create-the-settings-file). Never change it later. |

## Database

`DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_CHARSET` (`utf8mb4`), `DB_COLLATION` (`utf8mb4_unicode_ci`), `DB_PREFIX` (empty).

If the connection fails the visitor sees a short error page (HTTP 503) and the details go to `storage/logs/php-errors.log`.

## Sessions, cache, queue

| Variable | Default | Meaning |
| --- | --- | --- |
| `SESSION_DRIVER` | `file` | Where sessions are stored |
| `SESSION_LIFETIME` | `120` | Session lifetime, minutes |
| `CACHE_DRIVER` | `file` | `file` or `redis`. If Redis cannot be reached, the shop uses the file cache instead of failing. |
| `CACHE_PREFIX` | `corecommerce_` | Prefix of cache keys (useful when several shops share one Redis) |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` | `127.0.0.1`, `6379`, empty | Redis connection |
| `QUEUE_DRIVER` | `sync` | `sync`: background jobs run right after the response. `database`: jobs wait for the `queue_work` cron task. Failed jobs are retried in both modes. The photos of a CSV import have their own queue, which only cron runs (see [Cron and queue](cron-and-queue.md)). |
| `VIEW_CACHE` | `true` | `true` caches compiled templates (right for a live shop). `false` recompiles every time: use it while editing templates. |
| `CATALOG_COLUMNS` | `3` | Product cards in a row on category pages: `3` (9 products per portion) or `4` (12 per portion) |

## Mail

Mail is normally set up in the admin panel, and the settings saved there win. These variables are used only until then.

| Variable | Default | Meaning |
| --- | --- | --- |
| `MAIL_MAILER` | `log` | `log`: letters are not sent but written to `storage/logs/mail.log`. `smtp`: send through the server below. |
| `MAIL_HOST`, `MAIL_PORT` | empty, `587` | SMTP server |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | empty | SMTP login |
| `MAIL_ENCRYPTION` | `tls` | `tls`, `ssl` or empty |
| `MAIL_CAFILE` | not set | Optional path to an extra CA bundle (corporate or test mail server) |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `noreply@example.com`, `CoreCommerce` | Sender of the letters |

## Logging

| Variable | Default | Meaning |
| --- | --- | --- |
| `LOG_CHANNEL` | `stack` | Log channel |
| `LOG_LEVEL` | `info` | Lowest level that is written: `debug`, `info`, `warning`, `error` |
| `LOG_PHP_ERRORS` | `true` | Also write PHP errors to `storage/logs/php-errors.log` |

Logs are in `storage/logs/`. Passwords and keys are masked in log lines, and old daily log files are removed automatically.

## Themes

`THEME_DEFAULT` (`default`) is the theme used until another one is chosen in the admin panel. Themes are folders in `themes/`.

## Behind a proxy or CDN

| Variable | Default | Meaning |
| --- | --- | --- |
| `TRUST_PROXY` | `false` | Set `true` only when a reverse proxy or load balancer that ends TLS stands in front and clients cannot reach PHP directly. Then the `X-Forwarded-Proto` header is believed, which the HTTPS redirect needs. |
| `TRUSTED_PROXIES` | empty | Addresses or CIDR ranges of the proxies, comma separated. Read only with `TRUST_PROXY=true`. Empty means local and private addresses. Needed to see the real visitor address. |
| `SECURITY_DISABLE` | `false` | Emergency switch: `true` turns off the HTTPS redirect, HSTS and Content-Security-Policy set in the admin panel. Use it if a setting locked you out, then fix the setting and set it back to `false`. |

Without a CDN, checkout takes the default country from the Delivery settings. Behind a CDN (with `TRUST_PROXY=true`) it can use the country header (`CF-IPCountry`, CloudFront, `X-Country-Code`).

## Settings kept in `config.php`

A few settings live in `config.php` on purpose and are not editable in the admin panel:

- `updates.source`: `remote` (packages come from the update server) or `local` (from the folder `storage/local_updates/`)
- `updates.server_url`: address of the update server (HTTPS; HTTP only for localhost)
- `updates.trusted_keys`: extra public keys whose signature is trusted, for a fork or a company with its own update server
- `licenses.server_url`: address of the license server for paid plugins (HTTPS; HTTP only for localhost); see [Plugin development](plugins.md#paid-plugins-and-licenses)
- `licenses.trusted_keys`: extra public keys (base64) whose license tokens are trusted, for a seller with a license server of their own

See [Updates](updates.md).
