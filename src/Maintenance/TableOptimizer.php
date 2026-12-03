<?php

namespace App\Maintenance;

use CoreCommerce\Core\Database\Connection;

/**
 * "Optimize tables": OPTIMIZE TABLE for every table of the shop, one table per call, so the page can show a progress bar
 * and no single request runs long. The names always come from the list of real tables (never from the request as they are).
 * "Freed" is the drop of data + index size (information_schema); the free space of a shared InnoDB tablespace is not counted.
 */
class TableOptimizer
{
    private const ENGINES = ['InnoDB', 'MyISAM', 'Aria'];

    /** @return array<int,array{name:string,size:int}> */
    public function tables(): array
    {
        $this->freshStatistics();
        $prefix = Connection::getTablePrefix();
        $sql = "SELECT TABLE_NAME AS n, (DATA_LENGTH + INDEX_LENGTH) AS s FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE IN ('" . implode("','", self::ENGINES) . "')";
        $params = [];

        if ($prefix !== '') {
            $sql .= ' AND TABLE_NAME LIKE ?';
            $params[] = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $prefix) . '%';
        }

        $stmt = Connection::getInstance()->prepare($sql . ' ORDER BY TABLE_NAME');
        $stmt->execute($params);

        return array_map(fn (array $row): array => ['name' => (string) $row['n'], 'size' => (int) $row['s']], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Refreshes the size statistics of every table (cheap: InnoDB reads a sample of pages). Without it the "before" size can be an old
     * estimate and the report would show a wrong number. OPTIMIZE refreshes them for the "after" size by itself.
     */
    public function analyzeAll(): void
    {
        foreach (array_column($this->tables(), 'name') as $table) {
            try {
                Connection::getInstance()->query('ANALYZE TABLE `' . str_replace('`', '``', $table) . '`')->fetchAll();
            } catch (\Throwable) {
                // a table that cannot be analyzed is still optimized later
            }
        }
    }

    public function totalSize(): int
    {
        return array_sum(array_column($this->tables(), 'size'));
    }

    /**
     * @return array{table:string,ok:bool}
     * @throws \InvalidArgumentException when the name is not a table of the shop
     */
    public function optimize(string $table): array
    {
        if (!in_array($table, array_column($this->tables(), 'name'), true)) {
            throw new \InvalidArgumentException('Unknown table.');
        }

        $stmt = Connection::getInstance()->query('OPTIMIZE TABLE `' . str_replace('`', '``', $table) . '`');
        $ok = true;

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (strtolower((string) ($row['Msg_type'] ?? '')) === 'error') {
                $ok = false;
            }
        }

        return ['table' => $table, 'ok' => $ok];
    }

    /** MySQL 8 caches the sizes of information_schema for a day: without this the "after" number would equal the "before". */
    private function freshStatistics(): void
    {
        try {
            Connection::getInstance()->exec('SET SESSION information_schema_stats_expiry = 0');
        } catch (\Throwable) {
            // MariaDB and old MySQL have no such variable and no such cache
        }
    }
}
