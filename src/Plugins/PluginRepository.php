<?php

namespace App\Plugins;

use CoreCommerce\Core\Database\Connection;

/** Which plugins are switched on (table plugins). The plugin files themselves are the source of truth for what is installed. */
class PluginRepository
{
    /** @var array<string,bool>|null */
    private ?array $cache = null;

    /** @return array<string,bool> slug => enabled */
    public function states(): array
    {
        if ($this->cache === null) {
            $this->cache = [];

            try {
                $table = Connection::getQuotedTableName('plugins');

                foreach (Connection::getInstance()->query("SELECT slug, is_enabled FROM {$table}")->fetchAll(\PDO::FETCH_NUM) as [$slug, $enabled]) {
                    $this->cache[(string) $slug] = (int) $enabled === 1;
                }
            } catch (\PDOException $e) {
                error_log('Plugins table is not available: ' . $e->getMessage());
            }
        }

        return $this->cache;
    }

    public function isEnabled(string $slug): bool
    {
        return $this->states()[$slug] ?? false;
    }

    /** @return string[] */
    public function enabledSlugs(): array
    {
        return array_keys(array_filter($this->states()));
    }

    public function setEnabled(string $slug, bool $enabled): void
    {
        $table = Connection::getQuotedTableName('plugins');
        Connection::getInstance()->prepare("INSERT INTO {$table} (slug, is_enabled) VALUES (?, ?) ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled)")
            ->execute([$slug, $enabled ? 1 : 0]);
        $this->cache = null;
    }

    public function forget(string $slug): void
    {
        $table = Connection::getQuotedTableName('plugins');
        Connection::getInstance()->prepare("DELETE FROM {$table} WHERE slug = ?")->execute([$slug]);
        $this->cache = null;
    }
}
