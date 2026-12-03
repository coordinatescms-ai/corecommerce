<?php

namespace App\Plugins\Capabilities;

/**
 * The plugin has its own tables. The *.sql files of the folder (names like the shop's: 2026_11_12_000001_name.sql) are run in order:
 * when the plugin is enabled, and later for every new file (checked while an administrator works in the admin panel).
 * Every file must be safe to run twice (CREATE TABLE IF NOT EXISTS ...). Done files are remembered in the table pm_<slug>.
 * Tables are never dropped by the shop: disabling or deleting a plugin keeps its data.
 */
interface ProvidesMigrations
{
    public function migrationsPath(): string;
}
