# Plugin development

A plugin adds a feature to the shop without changing the core: a payment gateway, a delivery service, a widget, a report. Plugins live in `plugins/<slug>/`, one folder each.

A plugin runs only while it is **enabled**. The code of a disabled plugin is never included.

## Plugin or module?

| | Plugin | Module |
|---|---|---|
| Folder | `plugins/<slug>/` | `modules/<Name>/` |
| Switched on and off in the admin panel | Yes | No: the folder is present or not |
| Installed from a ZIP in the admin panel | Yes | No |
| Typical use | Optional features, payment, delivery | Internal building blocks of a shop |

See [Modules](modules.md).

## Folder layout

```
plugins/my-plugin/
├── plugin.json        Manifest (required)
├── plugin.php         Entry file (required): returns the class name
├── src/               Classes, namespace Plugins\MyPlugin\
├── migrations/        *.sql files for the plugin's own tables
├── lang/              <locale>/messages.php
├── views/             Twig templates
├── assets/            Public CSS, JS, images
└── README.md
```

## plugin.json

```json
{
    "slug": "my-plugin",
    "name": {"en": "My plugin", "de": "Mein Plugin"},
    "version": "1.0.0",
    "requires_core": "1.0.0",
    "author": "Your name",
    "author_url": "https://example.com",
    "description": {"en": "What it does."},
    "type": "other",
    "settings_url": "/admin/my-plugin/settings"
}
```

| Field | Rules |
|---|---|
| `slug` | Required. Lower-case letters, digits and hyphens, 2 to 49 characters. Must equal the folder name. |
| `name` | Required. A string or an object per locale, up to 100 characters. |
| `description` | A string or an object per locale, up to 500 characters. |
| `version` | Required, `major.minor.patch` with an optional suffix. |
| `requires_core` | Lowest core version the plugin works with. If the core is older, the plugin cannot be enabled. |
| `author` | Up to 100 characters. |
| `author_url` | Empty or an `https://` URL. |
| `type` | `other`, `delivery` or `payment`. |
| `settings_url` | Empty or a path inside the admin panel (`/admin/...`). A plugin cannot send the administrator to another site. |
| `paid` | Optional, `true` for a plugin that needs a license key (see [Paid plugins and licenses](#paid-plugins-and-licenses)). |
| `released_at` | The day this version was released, `YYYY-MM-DD`. Required when `paid` is `true`. |

The file must be smaller than 64 KB.

## plugin.php

The entry file prepares autoloading and **returns the class name**:

```php
<?php

spl_autoload_register(static function (string $class): void {
    $prefix = 'Plugins\\MyPlugin\\';

    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    }
});

return \Plugins\MyPlugin\MyPlugin::class;
```

## The plugin class

It implements `CoreCommerce\Core\Plugin\PluginInterface`:

| Method | When |
|---|---|
| `getName()`, `getVersion()`, `getDescription()`, `getAuthor()` | Information |
| `activate()` | Once, when the administrator enables the plugin (after its migrations ran) |
| `deactivate()` | When the administrator disables it |
| `boot()` | On every request while the plugin is enabled |

In `boot()` register services, hooks and slots. Keep it light: it runs on every request.

```php
public function boot(): void
{
    $app = Application::getInstance();

    $app->make(HookService::class)->add('checkout.order_created', function (int $orderId): void {
        // react to the order
    });

    Slots::add('product_buy_after', fn (array $ctx): string => '<p>...</p>');
}
```

See [Hooks and slots](hooks-and-slots.md).

## Capabilities

A plugin declares what else it provides by implementing small interfaces from `App\Plugins\Capabilities`. The core uses them only while the plugin is enabled.

| Interface | Method | What the core does |
|---|---|---|
| `ProvidesRoutes` | `registerRoutes()` | Calls it once per request before routing. Register routes with `RouteLoader`. |
| `ProvidesAdminMenu` | `adminMenu()` | Adds an admin sidebar item. Returns `['key' => ..., 'route' => '/admin/...', 'icon' => ...]`. The title is the translation `admin_menu_<key>`. |
| `ProvidesViews` | `viewsNamespace()`, `viewsPath()` | Makes templates available as `@<namespace>/file.twig`. The namespace matches `[a-z][a-z0-9_]{0,31}`. |
| `ProvidesTranslations` | `langPath()` | Adds the folder to the translator (see [Internationalization](i18n.md)). |
| `ProvidesAssets` | `assetsPath()` | Serves the folder at `/plugin-assets/<slug>/<file>`. Allowed extensions: css, js, png, jpg, jpeg, gif, webp, svg, woff, woff2. |
| `ProvidesMigrations` | `migrationsPath()` | Runs the SQL files of the folder (below). |

A plugin that implements none of them (for example a payment plugin) is not affected.

## Database tables

Put `*.sql` files in the migrations folder. File names sort in order, for example `2026_11_12_000001_create_requests.sql`.

- They run when the plugin is enabled, and later for every new file (checked when an administrator works in the admin panel), so an updated plugin can add tables.
- **Every file must be safe to run twice** (`CREATE TABLE IF NOT EXISTS`, and so on).
- Done files are remembered in a table `pm_<slug>` (hyphens become underscores).
- If a migration fails, the plugin is not enabled.
- The shop never drops plugin tables. Disabling or deleting a plugin keeps its data.

Use `TransactionManager` for multi-step writes (see [ORM and transactions](orm.md)). If the plugin's table has an ORM whitelist, register it in `boot()`.

## Product categories

A product has one main category (`products.category_id`) and any number of additional ones (table `product_categories`). The catalog, filters, search, counters and sitemap use all of them. Feeds, SEO masks, analytics and breadcrumbs use only the main one, and a plugin that maps or limits by category normally should too. To select every product of a category, use `App\Catalog\ProductCategories::condition()` or `::links()`.

## Payment plugins

`"type": "payment"`. The class implements `App\Payment\Contracts\PaymentPluginInterface`:

- `gateways(PaymentSettingsInterface $settings): array` returns objects implementing `App\Payment\PaymentGatewayInterface`.
- `langPath(): ?string`.

A gateway provides `code()` (unique, `[a-z0-9_]`, 2 to 40 characters), `labelKey()`, `isOnline()`, `settingsFields()` (the core renders and stores them and encrypts secrets), `isAvailable($currency)`, `formOrigins()`, `initiate($request)` and `parseNotification($rawBody, $post, $headers)`.

Flow: the order is placed as awaiting payment, the core calls `initiate()` and sends the buyer to the gateway. The gateway reports the result by webhook (`POST /payment/webhook/{gateway}`). `parseNotification()` must verify the signature and throw `InvalidNotificationException` on a bad one (the core answers 400) or `IgnoredNotificationException` for an irrelevant event (the core answers 200). The return page shows what the database says, never what the URL says. Optional abilities are separate interfaces (`RefundableInterface`, `StatusCheckInterface`).

If a gateway code already exists, the plugin cannot be enabled.

## Delivery plugins

`"type": "delivery"`. The class implements `App\Delivery\Contracts\CarrierPluginInterface`:

- `carriers(CarrierSettingsInterface $settings): array` returns objects implementing `App\Delivery\Contracts\CarrierInterface`.
- `langPath(): ?string`.

A carrier provides `code()`, `labelKey()`, `countries()` (ISO codes, empty for any), `settingsFields()`, `destinationFields()` (what the buyer must enter), `normalizeDestination($input)` (validate and drop unknown keys), `quote($request)`, `createsShipments()` and `createShipment($request)`. `createShipment()` runs in a background job, must be idempotent, and throws `TemporaryCarrierException` to retry later or `PermanentCarrierException` to stop.

## Installing and updating

In the admin panel, **Plugins** lists plugins, lets the administrator upload a ZIP, enable, disable and delete. A plugin must be disabled before it is deleted.

An archive has `plugin.json` and `plugin.php` in its root, or inside one top-level folder. The installer:

- accepts only listed file types (php, json, twig, css, js, images, svg, ico, md, txt, html, sql, xml, yml, yaml, fonts, plus `LICENSE`, `README`, `CHANGELOG`, `NOTICE`);
- refuses unsafe paths and symbolic links;
- limits the archive to 3000 entries, 50 MB unpacked and depth 12;
- accepts an update only when the version is **higher** than the installed one;
- unpacks to a temporary folder and swaps it in.

A plugin contains PHP and runs with the full rights of the shop. **Install plugins only from sources you trust.**

## Paid plugins and licenses

A seller can sell a plugin with a license key. The core only provides the shop side; the seller runs a **license server** between the shop and the payment platform, because the API key of the platform must never be shipped in a plugin.

Add to `plugin.json`:

```json
"paid": true,
"released_at": "2026-12-04"
```

Optional: `"license_grace_days": 14` (1 to 365) gives the plugin a grace period after the term, see point 5.

How it works:

1. The administrator opens **Plugins**, finds the plugin (it is marked **Paid**) and enters the license key. The key is sent once, with the plugin slug and the domain of the shop (from `APP_URL`, lower case, without `www.`), to the license server. The key is not stored.
2. The license server checks the key with the seller's platform and answers with a **token** signed with Ed25519. The token names the plugin, the domain and the date until which updates are included. The shop verifies the signature offline against the public keys it trusts (`App\Licensing\LicenseKeys`: the built-in key plus `licenses.trusted_keys` in `config.php`). The license keys are separate from the update keys.
3. A paid plugin can be switched on only while the shop holds a valid token for it. The Enable button stays disabled until then.
4. A token is valid for one domain only. If the shop database is copied to another domain, the plugin is not loaded there (a line is written to the error log).
5. **After the term.** By default the plugin keeps working: payments of a shop must not stop on a date. What ends is updates: a new version can be installed only if its `released_at` is not later than the `updates_until` date of the token. To get newer versions the administrator enters a new key. A plugin can choose a stricter rule with `license_grace_days` in `plugin.json`: after the term it keeps working for that many days, the license card on the **Plugins** page shows a warning with the last day, and when the days are over the plugin is not loaded (a line is written to the error log) and the Enable button stays disabled until a new key is entered. A version released after the term still cannot be installed during the grace days.

The license server is not part of the shop: the address is `licenses.server_url` in `config.php`. A key can belong to one domain. A seller frees it for a new domain with the reset tool of the license server.

Limits, stated plainly: PHP code on the buyer's server cannot be fully protected, and a token cannot be taken back after a refund. The mechanism keeps honest shops honest, binds a key to one domain, and ties updates to the paid term.

## Rules for plugin authors

- No hard-coded text. Ship `lang/<locale>/messages.php` for every language you support and prefix keys with your slug.
- Escape all output. Verify the CSRF token on your POST routes (it is checked for every POST by default) and protect admin routes with the `admin` middleware.
- Use prepared statements, or the ORM, for all SQL.
- Do not call outside services inside a database transaction.
- Do not depend on one country: no fixed currency, phone format or address layout.
- Do not edit core files. Use hooks, slots and the capability interfaces.
- Add tests (see [Testing](testing.md)).
- A plugin that fails to load is skipped and logged, so the shop keeps working. Still, keep errors out of `boot()`.
