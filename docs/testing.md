# Testing

The project has no test framework dependency. A test is a PHP script that ends with exit code `0` when it passes.

## Running the tests

```
php tests/run_all.php            # tests that need no database
php tests/run_all.php --db       # also the tests that use the database from .env
php tests/run_all.php --only=rate_limiter
php tests/run_all.php --verbose
```

Every test runs in its own PHP process. The runner prints one result and exits with `0` only if everything passed.

**The database tests create their own rows and remove them at the end. Run them on a development or test database, never on a live shop.** The database must hold the tables of `database/corecommerce.sql`.

Plugin tests live inside the plugin (`plugins/<slug>/tests/`). If the `plugins/` folder has no such plugin, its tests are skipped and counted as skipped.

To enable all installed plugins in a test database, run `php tests/Support/enable_plugins.php` once.

## Writing a test

Put the file under `tests/<Area>/name.php` and add its path to the list in `tests/run_all.php` (the plain list, or the database list if it needs the database). Keep it small and deterministic: no network, no real clock where a fixed date can be used.

```php
<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$fail = 0;
$check = function (string $name, bool $ok) use (&$fail): void {
    if (!$ok) {
        $fail++;
        echo "FAIL $name\n";
    }
};

$check('adds', 1 + 1 === 2);

echo $fail === 0 ? "OK\n" : "$fail failed\n";
exit($fail === 0 ? 0 : 1);
```

Test pure logic (the checkout `RuleEngine`, money, validators) without a database whenever you can. It is faster and runs everywhere.

## Continuous integration

`.github/workflows/ci.yml` runs on every push to `main` and every pull request, on PHP 8.1 and 8.3 with MySQL 8:

1. Checks the syntax of every PHP file.
2. Prepares `.env` and generates a key.
3. Imports `database/corecommerce.sql`, and `database/schema.sql` into a second, empty database (this proves a clean install works).
4. Switches on all plugins that exist.
5. Runs `php tests/run_all.php --db`.

A pull request should pass CI before it is merged.

## Before you commit

1. `php -l` on changed files, or run the tests.
2. `php tests/run_all.php --db` on your test database.
3. If you add text, add it to every language file (see [Internationalization](i18n.md)).
4. If you use a new Tailwind class, rebuild the CSS (see [Themes](themes.md)).
