<?php

declare(strict_types=1);

/**
 * Switches on every plugin of the project, exactly like the admin panel does (this creates the plugin tables).
 * Used by the continuous integration before the tests that need the database:  php tests/Support/enable_plugins.php
 * Needs the database from .env with the tables of database/schema.sql or database/corecommerce.sql.
 */
$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

use App\Plugins\PluginService;

/** @var PluginService $service */
$service = $app->getContainer()->make(PluginService::class);
$failed = 0;

foreach (glob(dirname(__DIR__, 2) . '/plugins/*', GLOB_ONLYDIR) ?: [] as $dir) {
    $slug = basename($dir);
    $result = $service->enable($slug);
    echo ($result['ok'] ? '  enabled  ' : '  FAILED   ') . $slug . ($result['ok'] ? '' : ' (' . (string) $result['error'] . ')') . "\n";
    $failed += $result['ok'] ? 0 : 1;
}

exit($failed === 0 ? 0 : 1);
