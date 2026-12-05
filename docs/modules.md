# Modules

A module is a part of the shop that is connected simply by being present in the `modules/` folder. There is no on and off switch and no installation in the admin panel.

**The module knows the core. The core does not know the module.** The core never mentions a module by name. If the folder is removed, the core works as before. If a module is broken, it is skipped and the error is logged, and the shop keeps working.

The bundled module is `Mailer` (see [Mail](mail.md)).

## Layout

```
modules/Mailer/
├── module.json
├── src/             Classes, namespace Modules\Mailer\
├── lang/            <locale>/messages.php
├── views/           Twig templates
└── rollback.sql     Optional: SQL that removes the module's tables (run it by hand if you remove the module on purpose)
```

## module.json

```json
{"name": "Mailer", "version": "0.2.0", "class": "Modules\\Mailer\\MailerModule"}
```

- The folder name matches `^[A-Z][A-Za-z0-9]{0,31}$` and equals `name`.
- `class` must start with `Modules\<Name>\` and implement `App\Modules\ModuleInterface`.
- Classes in `src/` are autoloaded by the namespace `Modules\<Name>\`. No Composer step is needed.

## Entry class

```php
use App\Modules\ModuleInterface;
use CoreCommerce\Core\Application;

final class MyModule implements ModuleInterface
{
    public function register(Application $app): void
    {
        // Runs on every start (web, cron, console), before boot().
        // Add services and extension points.
    }

    public function boot(Application $app): void
    {
        // Everything that needs all services to exist: routes, translations, menu.
    }
}
```

`register()` runs for all modules, then `boot()` for all of them. A failure in one module does not stop the others.

## What a module can use

A module plugs into the core through extension points:

| Extension point | Use |
|---|---|
| `App\Mail\MailTransportRegistry::register($code, $factory)` | Add a mail transport |
| `App\Support\Queue\JobRegistry::register($type, $factory)` | Add a background job type |
| `App\Cron\CronRegistry::register(CronTaskInterface $task)` | Add a scheduled task |
| `HookService` | Listen to hooks such as `checkout.order_created` |
| `ModuleLoader::views($namespace, $dir)` | Templates, used as `@namespace/file.twig` |
| `$app->make('translator')->addPath($dir)` | Translations (call it in `boot()`) |
| `App\Admin\AdminMenu::add($key, $route, $icon)` | An item in the admin sidebar |
| `RouteLoader` | Routes |
| `App\Http\CsrfExemptions::add($pattern)` | Exempt a path from the CSRF check, only for signed one-click or webhook URLs |
| `App\Security\CspPolicy::allow($directive, $origin)` | Allow an external origin in the Content Security Policy |

Use the CSRF exemption and the CSP only when you really need them, and only for exact paths and origins.

## Module or plugin?

Use a plugin if the administrator should be able to switch the feature on and off or install it from a ZIP. Use a module for a building block that belongs to the project itself.
