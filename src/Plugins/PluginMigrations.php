<?php

namespace App\Plugins;

use App\Database\Migrations\MigrationRunner;
use App\Plugins\Capabilities\ProvidesMigrations;
use CoreCommerce\Core\Database\Connection;

/** Runs the migrations of one plugin (see ProvidesMigrations). Each plugin has its own list of done files, so file names never collide. */
final class PluginMigrations
{
    /** @return array{done: int, failed: ?string, error: ?string} */
    public static function run(string $slug, ProvidesMigrations $plugin): array
    {
        $dir = rtrim($plugin->migrationsPath(), '/\\');

        if (!is_dir($dir)) {
            return ['done' => 0, 'failed' => null, 'error' => null];
        }

        $table = Connection::getQuotedTableName('pm_' . str_replace('-', '_', $slug));
        $runner = new MigrationRunner(Connection::getInstance(), $dir, $dir . '/rollbacks', $table);

        return $runner->applyAll();
    }
}
