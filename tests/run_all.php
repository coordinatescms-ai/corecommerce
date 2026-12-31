<?php

declare(strict_types=1);

/**
 * Runs every automatic test of the project, each in its own PHP process, and reports one result.
 *
 *   php tests/run_all.php            tests that need no database
 *   php tests/run_all.php --db       also the tests that use the database from .env (it must contain the tables of
 *                                    database/corecommerce.sql; run "php tests/Support/enable_plugins.php" once first)
 *   php tests/run_all.php --only=paypal    only the tests whose path contains the text
 *   php tests/run_all.php --verbose        show the output of every test, not only of the failed ones
 *
 * A test passes when its process ends with exit code 0. The exit code of this script is 0 only if all tests passed.
 * The DB tests make their own rows and remove them at the end; run them on a development or test database, never on a live shop.
 */

$root = dirname(__DIR__);

$plain = [
    'tests/Core/rules_groups.php',
    'tests/Licensing/license.php',
    'tests/Licensing/plugin_updates.php',
    'tests/Http/local_url.php',
    'tests/Http/locale_url.php',
    'tests/Http/request_pipeline.php',
    'tests/I18n/locale_packs.php',
    'tests/I18n/language_pack_installer.php',
    'tests/I18n/lang_keys.php',
    'tests/I18n/replacements.php',
    'tests/Themes/minimal_theme.php',
    'tests/Security/client_ip.php',
    'tests/Security/sanitizers.php',
    'tests/Support/catalog_filters_cache.php',
    'tests/Support/error_page.php',
    'tests/Support/key_generate.php',
    'tests/Support/logger.php',
    'tests/Support/rate_limiter.php',
    'tests/Support/request_bag.php',
    'plugins/cookie-consent/tests/run.php',
    'plugins/google-merchant/tests/run.php',
    'plugins/hotline/tests/run.php',
    'plugins/hotline/tests/bids.php',
    'plugins/paypal/tests/run.php',
    'plugins/prom-ua/tests/run.php',
    'plugins/prom-ua/tests/feed.php',
    'plugins/stripe-tax/tests/run.php',
];

$database = [
    'tests/Catalog/admin_product_list.php',
    'tests/Catalog/extra_categories.php',
    'tests/Import/product_import.php',
    'tests/Import/photo_background.php',
    'tests/Import/attributes.php',
    'tests/Import/variants.php',
    'tests/Import/export.php',
    'tests/Profit/schema.php',
    'tests/Profit/cost.php',
    'tests/Profit/orders.php',
    'tests/Profit/report.php',
    'tests/Profit/events.php',
    'tests/Profit/journal.php',
    'tests/Translation/catalog_translations.php',
    'tests/Translation/content_translations.php',
    'tests/Translation/category_translations.php',
    'tests/Translation/dictionary_translations.php',
    'tests/Translation/product_translations.php',
    'tests/Translation/storefront_translations.php',
    'plugins/abandoned-carts/tests/run.php',
    'plugins/paypal/tests/shop.php',
    'plugins/prom-ua/tests/orders.php',
    'plugins/prom-ua/tests/sync.php',
];

$withDatabase = false;
$only = null;
$verbose = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--db') {
        $withDatabase = true;
    } elseif ($arg === '--verbose') {
        $verbose = true;
    } elseif (str_starts_with($arg, '--only=')) {
        $only = substr($arg, 7);
    } else {
        fwrite(STDERR, "Unknown option: {$arg}\n");
        exit(2);
    }
}

$tests = $withDatabase ? array_merge($plain, $database) : $plain;

if ($only !== null) {
    $tests = array_values(array_filter($tests, static fn (string $t): bool => str_contains($t, $only)));
}

if ($tests === []) {
    fwrite(STDERR, "No test matches.\n");
    exit(2);
}

$failed = [];
$skipped = 0;
$started = microtime(true);

foreach ($tests as $test) {
    $file = $root . '/' . $test;

    if (!is_file($file)) {
        if (str_starts_with($test, 'plugins/')) {
            echo "  skipped  {$test} (plugin is not installed)\n";
            $skipped++;
            continue;
        }

        $failed[] = $test;
        echo "  MISSING  {$test}\n";
        continue;
    }

    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=E_ALL', $file],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $root
    );

    if (!is_resource($process)) {
        $failed[] = $test;
        echo "  ERROR    {$test} (cannot start PHP)\n";
        continue;
    }

    $t = microtime(true);
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($process);
    $ok = $code === 0;

    printf("  %-8s %s (%.1fs)\n", $ok ? 'ok' : 'FAILED', $test, microtime(true) - $t);

    if (!$ok) {
        $failed[] = $test;
    }

    if (!$ok || $verbose) {
        echo preg_replace('/^/m', '      | ', rtrim($output)) . "\n";
    }
}

printf("\n%d of %d passed, %d skipped, in %.1fs\n", count($tests) - count($failed) - $skipped, count($tests) - $skipped, $skipped, microtime(true) - $started);

if ($failed !== []) {
    echo "Failed:\n  " . implode("\n  ", $failed) . "\n";
    exit(1);
}

exit(0);
