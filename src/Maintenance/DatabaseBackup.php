<?php

namespace App\Maintenance;

use CoreCommerce\Core\Database\Connection;

/**
 * "Create backup": a plain SQL dump written by PHP (no mysqldump needed, so it works on any hosting and under OSPanel).
 * Files live in storage/backups, outside the web root, and are given out only through the admin download address.
 * Rows are read one by one (not buffered), so a big table does not fill the memory. The newest KEEP files are kept.
 */
class DatabaseBackup
{
    public const KEEP = 5;
    public const NAME_PATTERN = '/^backup_[A-Za-z0-9_\-]{1,64}_\d{8}_\d{6}\.sql$/';
    private const ROWS_PER_INSERT = 100;

    public function __construct(private string $directory)
    {
    }

    /** @return array{file:string,bytes:int,tables:int} */
    public function create(): array
    {
        $this->prepareDirectory();
        @set_time_limit(0);

        $pdo = Connection::getInstance();
        $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $file = 'backup_' . (preg_replace('/[^A-Za-z0-9_\-]/', '', $dbName) ?: 'db') . '_' . date('Ymd_His') . '.sql';
        $final = $this->directory . DIRECTORY_SEPARATOR . $file;
        $tmp = $final . '.tmp';
        $handle = fopen($tmp, 'wb');

        if ($handle === false) {
            throw new \RuntimeException('maint_error_backup_write');
        }

        $tables = 0;

        try {
            fwrite($handle, "-- CoreCommerce backup of `{$dbName}`, " . date('Y-m-d H:i:s') . "\n-- Restore: import this file into an empty database.\n\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

            foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_NUM) as [$table]) {
                $this->dumpTable($pdo, $handle, (string) $table);
                $tables++;
            }

            fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n");
            fclose($handle);

            if (!rename($tmp, $final)) {
                throw new \RuntimeException('maint_error_backup_write');
            }
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            @unlink($tmp);

            throw $e;
        }

        $bytes = (int) filesize($final);
        $this->rotate($file);

        return ['file' => $file, 'bytes' => $bytes, 'tables' => $tables];
    }

    /** @return string|null full path of an existing backup, null for anything else (the name is checked, never trusted) */
    public function path(string $file): ?string
    {
        if (!preg_match(self::NAME_PATTERN, $file)) {
            return null;
        }

        $path = $this->directory . DIRECTORY_SEPARATOR . $file;

        return is_file($path) && !is_link($path) ? $path : null;
    }

    private function dumpTable(\PDO $pdo, $handle, string $table): void
    {
        $quoted = '`' . str_replace('`', '``', $table) . '`';
        $create = $pdo->query('SHOW CREATE TABLE ' . $quoted)->fetch(\PDO::FETCH_NUM);

        fwrite($handle, "DROP TABLE IF EXISTS {$quoted};\n" . $create[1] . ";\n\n");

        $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

        try {
            $stmt = $pdo->query('SELECT * FROM ' . $quoted);
            $batch = [];
            $columns = null;

            while (($row = $stmt->fetch(\PDO::FETCH_NUM)) !== false) {
                if ($columns === null) {
                    $names = [];

                    for ($i = 0; $i < $stmt->columnCount(); $i++) {
                        $names[] = '`' . str_replace('`', '``', (string) $stmt->getColumnMeta($i)['name']) . '`';
                    }

                    $columns = '(' . implode(', ', $names) . ')';
                }

                $batch[] = '(' . implode(', ', array_map(fn ($v): string => $this->literal($pdo, $v), $row)) . ')';

                if (count($batch) >= self::ROWS_PER_INSERT) {
                    fwrite($handle, "INSERT INTO {$quoted} {$columns} VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }

            $stmt->closeCursor();

            if ($batch !== []) {
                fwrite($handle, "INSERT INTO {$quoted} {$columns} VALUES\n" . implode(",\n", $batch) . ";\n");
            }
        } finally {
            $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }

        fwrite($handle, "\n");
    }

    private function literal(\PDO $pdo, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        $value = (string) $value;

        if ($value === '') {
            return "''";
        }

        // binary data (BLOB) is not valid text: write it as hex
        if (!mb_check_encoding($value, 'UTF-8')) {
            return '0x' . bin2hex($value);
        }

        return $pdo->quote($value);
    }

    private function prepareDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('maint_error_backup_write');
        }

        // the folder is outside the web root; these two files are a second lock for a server that is set up wrongly
        foreach (['.htaccess' => "Require all denied\nDeny from all\n", 'index.html' => ''] as $name => $content) {
            if (!is_file($this->directory . DIRECTORY_SEPARATOR . $name)) {
                @file_put_contents($this->directory . DIRECTORY_SEPARATOR . $name, $content);
            }
        }

        if (!is_writable($this->directory)) {
            throw new \RuntimeException('maint_error_backup_write');
        }
    }

    /** Keeps the newest KEEP backups by the date in the name (not by the database name in front of it); the file just made is never removed. */
    private function rotate(string $current): void
    {
        $files = array_values(array_filter(scandir($this->directory) ?: [], fn (string $n): bool => (bool) preg_match(self::NAME_PATTERN, $n)));
        usort($files, fn (string $a, string $b): int => [substr($b, -19), $b] <=> [substr($a, -19), $a]);

        foreach (array_slice($files, self::KEEP) as $old) {
            if ($old !== $current) {
                @unlink($this->directory . DIRECTORY_SEPARATOR . $old);
            }
        }
    }
}
