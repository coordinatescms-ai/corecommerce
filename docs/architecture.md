# Architecture

CoreCommerce is split into a **framework** and an **application**.

- The **framework** (`packages/framework`, installed to `vendor/corecommerce/framework` by Composer) is generic infrastructure: the container, ORM, routing, hooks, rules engine, security primitives, templates and translations. It knows nothing about shops.
- The **application** (`src/`, `themes/`, `modules/`, `plugins/`) is the shop: catalog, cart, checkout, orders, tax, delivery, payment, admin panel.

The framework is installed through Composer (a path repository in `composer.json`), so it can be updated on its own.

## Folders

```
project/
├── public/            Web root: index.php, assets/ (built CSS and JS), uploads/
├── src/               Application code
│   ├── Controllers/   Thin controllers: read the request, call services, render
│   ├── Services/      Business logic
│   ├── Models/        ORM models
│   ├── Admin/         Admin panel menu and controllers (its templates are in themes/<theme>/views/admin)
│   ├── lang/          Translations: en, uk, de (messages.php)
│   └── routes.php     Public routes
├── packages/framework Framework source
├── modules/           Modules (the core does not know about them)
├── plugins/           Plugins, one folder each
├── themes/            Themes: default, modern, minimal
├── database/          schema.sql, corecommerce.sql, migrations/
├── bin/               console, release
├── scripts/           Cron scripts and tools
├── tests/             Plain PHP test scripts and run_all.php
├── storage/           Logs, cache, sessions, backups (not in git)
├── config.php         Paths and settings read from .env
├── .env               Server settings (not in git)
└── cron_manager.php   The only file the OS cron starts
```

## One request, step by step

`public/index.php` is the only entry point. It registers the logger and the error page, starts the application and hands the request to `App\Bootstrap\WebKernel`.

1. `config.php` defines the paths, loads the Composer autoloader and `.env`, and builds the `$config` array.
2. The logger and the last-resort error page are registered. If anything fails later, the visitor sees a short page and the details go to `storage/logs/php-errors.log`.
3. `Application::bootstrap()` registers the core services in the container (templates, locale and translator, authentication, CSRF protection, admin guard, hooks, rules engine, UI library), connects the database layer and registers the core route middleware `auth`, `guest` and `admin`.
4. `ShopServices` registers the shop's services and the modules.
5. `RequestSecurity`: HTTPS redirect, HSTS and Content-Security-Policy from the admin settings, real client address (behind a proxy), session cookie flags.
6. `ExtensionBoot`: carriers, payment plugins, modules (they add their routes) and integrations are started.
7. `LocaleBootstrap`: time zone and language; the language code is taken off addresses such as `/de/...`.
8. The routes of the controllers and `src/routes.php` are loaded and the address is matched.
9. `ViewBootstrap`: active theme, template functions and the variables of every page. A variable reads the database only when a template uses it.
10. Store status (503 while closed), CSRF check, then `RouteDispatcher` runs the middleware and the controller.

| Class in `src/Bootstrap/` | Responsibility |
|---|---|
| `WebKernel` | The order of the steps; 404, 503, 413 and CSRF answers |
| `ShopServices` | Services in the container |
| `RequestSecurity` | Security headers, client address, session |
| `ExtensionBoot` | Carriers, plugins, modules, integrations, sync queue |
| `LocaleBootstrap` | Time zone and language |
| `ViewBootstrap`, `TemplateFunctions` | Theme, template variables and functions |
| `RouteDispatcher` | Middleware and controller |
| `ThemePreviewBanner` | The bar shown while an administrator previews a theme |

## Layers

- **Controllers** stay thin: no SQL, no business rules. They validate input, call a service and render a template.
- **Services** hold the business logic and talk to the database through the ORM.
- **Models** (ORM) map tables to objects. Column names used in dynamic queries are checked against a whitelist (`ColumnValidator`), so a column name coming from a request can never reach SQL unchecked.
- **Templates** are Twig, with the built Tailwind CSS. Nothing in a template is hardcoded text: every string comes from the translation files.

## Transactions

`TransactionManager::transaction()` supports **nested transactions**: it counts the depth, and only the outermost call really starts and commits; an inner call uses a savepoint. This lets a service run inside a bigger transaction (for example stock changes inside order creation) without knowing about it. The value returned by the callback is returned by `transaction()`.

```php
use CoreCommerce\Core\TransactionManager;

TransactionManager::transaction(function () {
    // work that must be all-or-nothing; may call other code that opens its own transaction()
});
```

An exception rolls back the level it was thrown in and is rethrown. The outermost call also retries (3 attempts by default) when the database reports a lock conflict such as a deadlock.

## Extension points

| Mechanism | Used for | Knows about the core? |
| --- | --- | --- |
| **Hooks** (`HookService`) | React to events and change values at fixed points, for example when an order is created or while the price is being calculated | The core defines the hooks, extensions subscribe |
| **Theme slots** | A plugin adds HTML at a fixed place of a template (for example the page head or bottom) | Templates define the slots |
| **Plugins** | A feature that can be switched on and off in the admin panel: a payment gateway, a delivery carrier, a feed, a chat. Has its own routes, views, translations, migrations and admin pages | The core exposes capability interfaces, the plugin implements them |
| **Modules** | A deeper add-on that extends the core through its extension points | A module knows the core; the core never knows the module. If the folder is absent the core works as before |
| **Themes** | Templates and assets of the storefront and the admin panel | |
| **Rules engine** | Configurable conditions and actions of the checkout process (for example which delivery or payment method is offered) | |

A plugin or module that fails to load is skipped and logged; the shop keeps working.

## Principles

- **No hardcoded text.** Every visible string is in `src/lang/<locale>/messages.php` or in the plugin's own `lang/` folder. Adding a language means adding translation files.
- **Not tied to any country.** Countries, regions, currencies, taxes, delivery and payment are data and plugins, not code.
- **Safe by default.** CSRF protection on forms, prepared statements, escaped output, Content-Security-Policy with nonces, secrets encrypted with a key derived from `APP_KEY`, an admin guard on every admin route, login monitoring and rate limiting.
- **Plain PHP.** No framework dependencies. `declare(strict_types=1)` in all new code; older files are converted as they are edited.
