<?php

namespace App\Update;

use CoreCommerce\Core\Database\Connection;

/** Table update_log: what was installed (or rolled back) and when. Created on first use, like schema_migrations. */
class UpdateLog
{
    private function table(): string
    {
        return Connection::getQuotedTableName('update_log');
    }

    public function ensureTable(): void
    {
        Connection::getInstance()->exec("CREATE TABLE IF NOT EXISTS {$this->table()} (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            from_version VARCHAR(20) NOT NULL,
            to_version VARCHAR(20) NOT NULL,
            status VARCHAR(20) NOT NULL,
            files_new INT UNSIGNED NOT NULL DEFAULT 0,
            files_changed INT UNSIGNED NOT NULL DEFAULT 0,
            files_removed INT UNSIGNED NOT NULL DEFAULT 0,
            migrations INT UNSIGNED NOT NULL DEFAULT 0,
            modified_files TEXT NULL,
            backup_files VARCHAR(120) NULL,
            backup_db VARCHAR(190) NULL,
            error TEXT NULL,
            started_at DATETIME NOT NULL,
            finished_at DATETIME NOT NULL,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /** @param array<string,mixed> $row status: success | rolled_back | failed */
    public function add(array $row): void
    {
        $this->ensureTable();
        $stmt = Connection::getInstance()->prepare("INSERT INTO {$this->table()}
            (from_version, to_version, status, files_new, files_changed, files_removed, migrations, modified_files, backup_files, backup_db, error, started_at, finished_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            (string) $row['from'], (string) $row['to'], (string) $row['status'],
            (int) ($row['new'] ?? 0), (int) ($row['changed'] ?? 0), (int) ($row['removed'] ?? 0), (int) ($row['migrations'] ?? 0),
            empty($row['modified']) ? null : json_encode($row['modified'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $row['backup_files'] ?? null, $row['backup_db'] ?? null,
            isset($row['error']) ? mb_substr((string) $row['error'], 0, 2000) : null,
            gmdate('Y-m-d H:i:s', (int) ($row['started'] ?? time())), gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** Newest first; an empty list when the table does not exist yet. @return list<array<string,mixed>> */
    public function recent(int $limit = 10): array
    {
        try {
            $rows = Connection::getInstance()->query("SELECT * FROM {$this->table()} ORDER BY id DESC LIMIT " . max(1, min(100, $limit)))->fetchAll();
        } catch (\PDOException) {
            return [];
        }

        foreach ($rows as &$row) {
            $row['modified_files'] = is_string($row['modified_files']) ? (json_decode($row['modified_files'], true, 4) ?: []) : [];
        }

        return $rows;
    }
}
