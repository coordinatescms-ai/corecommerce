<?php

namespace App\Services;

use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * Key/value settings of the shop (table `settings`). Values are strings (or null = not set).
 * The whole table is read once per request.
 */
class SettingsService
{
    /** @var array<string,?string>|null */
    private ?array $cache = null;

    public function get(string $key, ?string $default = null): ?string
    {
        $all = $this->all();

        return array_key_exists($key, $all) && $all[$key] !== null ? $all[$key] : $default;
    }

    /**
     * @return array<string,?string>
     */
    public function all(): array
    {
        if ($this->cache === null) {
            $table = Connection::getQuotedTableName('settings');
            $rows = Connection::getInstance()->query("SELECT setting_key, setting_value FROM {$table}")->fetchAll(\PDO::FETCH_NUM);
            $this->cache = [];

            foreach ($rows as [$key, $value]) {
                $this->cache[(string) $key] = $value !== null ? (string) $value : null;
            }
        }

        return $this->cache;
    }

    /**
     * Writes several settings atomically.
     *
     * @param array<string,?string> $values key => value
     */
    public function setMany(array $values): void
    {
        foreach (array_keys($values) as $key) {
            if (!is_string($key) || !preg_match('/^[a-z0-9_.]{1,100}$/', $key)) {
                throw new \InvalidArgumentException('Invalid setting key.');
            }
        }

        $table = Connection::getQuotedTableName('settings');

        TransactionManager::transaction(function () use ($values, $table) {
            $stmt = Connection::getInstance()->prepare(
                "INSERT INTO {$table} (setting_key, setting_value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
            );

            foreach ($values as $key => $value) {
                $stmt->execute([$key, $value]);
            }
        });

        $this->cache = null;
    }
}
