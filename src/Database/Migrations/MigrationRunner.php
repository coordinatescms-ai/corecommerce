<?php

namespace App\Database\Migrations;

use CoreCommerce\Core\Database\Connection;
use PDO;

/**
 * Runs the SQL files of database/migrations and remembers which ones are done (table schema_migrations).
 *
 * Every shipped migration is safe to run twice, so a database that was updated by hand can simply be marked as
 * "done" or have the files run again. MySQL commits every structure change at once, so a file that stops halfway
 * keeps what it already did: it is recorded as "failed", shows the error, and can be run again after the cause is fixed.
 */
final class MigrationRunner
{
    public const KEY_PATTERN = '/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]{1,80}$/';
    public const LOCK = 'corecommerce_migrations';
    public const MAX_FILE = 1048576;
    private const ERROR_MAX = 2000;

    public function __construct(private PDO $pdo, private string $dir, private string $rollbackDir, private string $table)
    {
    }

    /** The runner for this shop: its database connection and the shop's own folders. */
    public static function default(): self
    {
        $root = dirname(__DIR__, 3);

        return new self(Connection::getInstance(), $root . '/database/migrations', $root . '/database/rollbacks', Connection::getQuotedTableName('schema_migrations'));
    }

    public function ensureTable(): void
    {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS {$this->table} (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(190) NOT NULL,
            checksum CHAR(64) NOT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'applied',
            method VARCHAR(10) NOT NULL DEFAULT 'run',
            duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
            error TEXT NULL,
            applied_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY schema_migrations_name_unique (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /**
     * All migrations, newest first.
     *
     * @return list<array{key:string,summary:string,status:string,method:string,applied_at:?string,duration_ms:int,error:?string,changed:bool,has_rollback:bool,rollback_warning:string}>
     */
    public function items(): array
    {
        $this->ensureTable();
        $rows = [];

        foreach ($this->pdo->query("SELECT name, checksum, status, method, duration_ms, error, applied_at FROM {$this->table}")->fetchAll() as $row) {
            $rows[(string) $row['name']] = $row;
        }

        $items = [];

        foreach ($this->files() as $key) {
            $sql = (string) file_get_contents($this->path($key));
            $row = $rows[$key] ?? null;
            unset($rows[$key]);
            $rollback = $this->rollbackPath($key);
            $items[$key] = [
                'key' => $key,
                'summary' => SqlScript::firstComment($sql),
                'status' => $row === null ? 'pending' : ($row['status'] === 'failed' ? 'failed' : 'applied'),
                'method' => $row === null ? '' : (string) $row['method'],
                'applied_at' => $row['applied_at'] ?? null,
                'duration_ms' => (int) ($row['duration_ms'] ?? 0),
                'error' => $row['error'] ?? null,
                'changed' => $row !== null && $row['status'] === 'applied' && !hash_equals((string) $row['checksum'], hash('sha256', $sql)),
                'has_rollback' => is_file($rollback),
                'rollback_warning' => is_file($rollback) ? SqlScript::firstComment((string) file_get_contents($rollback)) : '',
            ];
        }

        // Recorded as done, but the file is gone (a migration of another version of the shop).
        foreach ($rows as $key => $row) {
            $items[$key] = ['key' => $key, 'summary' => '', 'status' => 'missing', 'method' => (string) $row['method'], 'applied_at' => $row['applied_at'], 'duration_ms' => (int) $row['duration_ms'], 'error' => null, 'changed' => false, 'has_rollback' => false, 'rollback_warning' => ''];
        }

        krsort($items, SORT_STRING);

        return array_values($items);
    }

    /** @return array{ok:bool,error:?string} */
    public function apply(string $key): array
    {
        $this->ensureTable();

        if (!$this->known($key)) {
            return ['ok' => false, 'error' => 'migr_error_unknown'];
        }

        if ($this->recordedStatus($key) === 'applied') {
            return ['ok' => false, 'error' => 'migr_error_already'];
        }

        return $this->locked(function () use ($key): array {
            if ($this->recordedStatus($key) === 'applied') {
                return ['ok' => false, 'error' => 'migr_error_already'];
            }

            $sql = $this->read($this->path($key));

            if ($sql === null) {
                return ['ok' => false, 'error' => 'migr_error_unknown'];
            }

            $started = microtime(true);

            try {
                $this->execute($sql);
            } catch (\Throwable $e) {
                $this->record($key, $sql, 'failed', 'run', (int) round((microtime(true) - $started) * 1000), $e->getMessage());

                return ['ok' => false, 'error' => null];
            }

            $this->record($key, $sql, 'applied', 'run', (int) round((microtime(true) - $started) * 1000), null);

            return ['ok' => true, 'error' => null];
        });
    }

    /**
     * Runs every migration that is not done yet, oldest first, and stops at the first failure.
     *
     * @return array{done:int,failed:?string,error:?string}
     */
    public function applyAll(): array
    {
        $done = 0;
        $pending = array_reverse(array_filter($this->items(), fn (array $i): bool => in_array($i['status'], ['pending', 'failed'], true)));

        foreach ($pending as $item) {
            $result = $this->apply($item['key']);

            if (!$result['ok']) {
                return ['done' => $done, 'failed' => $item['key'], 'error' => $result['error']];
            }

            $done++;
        }

        return ['done' => $done, 'failed' => null, 'error' => null];
    }

    /** Records a migration as done without running it (the database was already updated by hand). */
    public function markApplied(string $key): bool
    {
        $this->ensureTable();

        if (!$this->known($key) || $this->recordedStatus($key) === 'applied') {
            return false;
        }

        $sql = $this->read($this->path($key));

        if ($sql === null) {
            return false;
        }

        $this->record($key, $sql, 'applied', 'marked', 0, null);

        return true;
    }

    public function markAll(): int
    {
        $count = 0;

        foreach ($this->items() as $item) {
            if (in_array($item['status'], ['pending', 'failed'], true) && $this->markApplied($item['key'])) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Undoes one migration with its file from database/rollbacks. Only the newest recorded migration can be undone,
     * and only when the person typed its name: rollbacks drop tables and the data in them.
     *
     * @return array{ok:bool,error:?string}
     */
    public function rollback(string $key, string $confirm): array
    {
        $this->ensureTable();

        if (!$this->known($key) || $this->recordedStatus($key) !== 'applied' || !is_file($this->rollbackPath($key))) {
            return ['ok' => false, 'error' => 'migr_error_no_rollback'];
        }

        if (!hash_equals($this->shortName($key), trim($confirm))) {
            return ['ok' => false, 'error' => 'migr_error_confirm'];
        }

        $later = $this->pdo->prepare("SELECT COUNT(*) FROM {$this->table} WHERE name > ? AND status = 'applied'");
        $later->execute([$key]);

        if ((int) $later->fetchColumn() > 0) {
            return ['ok' => false, 'error' => 'migr_error_not_latest'];
        }

        return $this->locked(function () use ($key): array {
            $sql = $this->read($this->rollbackPath($key));

            if ($sql === null) {
                return ['ok' => false, 'error' => 'migr_error_no_rollback'];
            }

            try {
                $this->execute($sql);
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => null, 'detail' => $this->clip($e->getMessage())];
            }

            $this->pdo->prepare("DELETE FROM {$this->table} WHERE name = ?")->execute([$key]);

            return ['ok' => true, 'error' => null];
        });
    }

    /** @return array{sql:string,rollback:?string}|null */
    public function sources(string $key): ?array
    {
        if (!$this->known($key)) {
            return null;
        }

        $sql = $this->read($this->path($key));

        if ($sql === null) {
            return null;
        }

        return ['sql' => $sql, 'rollback' => is_file($this->rollbackPath($key)) ? $this->read($this->rollbackPath($key)) : null];
    }

    /** The name that must be typed to undo a migration: the file name without the date and the number. */
    public function shortName(string $key): string
    {
        return (string) preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $key);
    }

    /** @return list<string> keys of the files, oldest first */
    private function files(): array
    {
        $keys = [];

        foreach (glob($this->dir . '/*.sql') ?: [] as $file) {
            $key = basename($file, '.sql');

            if (preg_match(self::KEY_PATTERN, $key) && is_file($file)) {
                $keys[] = $key;
            }
        }

        sort($keys, SORT_STRING);

        return $keys;
    }

    private function known(string $key): bool
    {
        return preg_match(self::KEY_PATTERN, $key) === 1 && in_array($key, $this->files(), true);
    }

    private function path(string $key): string
    {
        return $this->dir . '/' . $key . '.sql';
    }

    /** 2026_10_18_000003_plugins -> 2026_10_18_plugins_rollback.sql */
    private function rollbackPath(string $key): string
    {
        return $this->rollbackDir . '/' . preg_replace('/^(\d{4}_\d{2}_\d{2})_\d{6}_(.+)$/', '$1_$2', $key) . '_rollback.sql';
    }

    private function read(string $path): ?string
    {
        $size = @filesize($path);

        if ($size === false || $size > self::MAX_FILE) {
            return null;
        }

        $sql = file_get_contents($path);

        return $sql === false ? null : $sql;
    }

    private function recordedStatus(string $key): ?string
    {
        $stmt = $this->pdo->prepare("SELECT status FROM {$this->table} WHERE name = ?");
        $stmt->execute([$key]);
        $status = $stmt->fetchColumn();

        return $status === false ? null : (string) $status;
    }

    private function record(string $key, string $sql, string $status, string $method, int $ms, ?string $error): void
    {
        $this->pdo->prepare("INSERT INTO {$this->table} (name, checksum, status, method, duration_ms, error, applied_at) VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE checksum = VALUES(checksum), status = VALUES(status), method = VALUES(method), duration_ms = VALUES(duration_ms), error = VALUES(error), applied_at = VALUES(applied_at)")
            ->execute([$key, hash('sha256', $sql), $status, $method, $ms, $error === null ? null : $this->clip($error), gmdate('Y-m-d H:i:s')]);
    }

    private function execute(string $sql): void
    {
        // Text protocol with buffered results: PREPARE/EXECUTE are not allowed in the native prepared-statement protocol,
        // and an EXECUTE that returns a row (the "SELECT 1" of a skipped step) must be read to the end before the next statement.
        $emulate = $this->pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES);
        $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
        $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);

        try {
            foreach (SqlScript::split($sql) as $statement) {
                $result = $this->pdo->query($statement);

                if ($result !== false && $result->columnCount() > 0) {
                    $result->fetchAll();
                }

                if ($result !== false) {
                    $result->closeCursor();
                }
            }
        } finally {
            $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, (bool) $emulate);
        }
    }

    private function clip(string $text): string
    {
        return mb_substr($text, 0, self::ERROR_MAX);
    }

    /**
     * One runner at a time: two administrators (or an administrator and the console) must not run the same file together.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    private function locked(callable $work): mixed
    {
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([self::LOCK]);

        if ((int) $lock->fetchColumn() !== 1) {
            return ['ok' => false, 'error' => 'migr_error_busy'];
        }

        try {
            return $work();
        } finally {
            $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([self::LOCK]);
        }
    }
}
