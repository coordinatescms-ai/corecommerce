<?php

namespace App\Cron;

use CoreCommerce\Core\Database\Connection;

/** SQL of the cron tables. Every DATETIME here is UTC and passed from PHP, never taken from the database clock, so the PHP and MySQL time zones cannot disagree. */
class CronRepository
{
    public const FAILED_KEEP_DAYS = 30;
    public const OK_KEEP = 50;
    public const FAILED_KEEP = 100;

    public static function utc(?\DateTimeInterface $time = null): string
    {
        return ($time ? \DateTimeImmutable::createFromInterface($time) : new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return array<int,array<string,mixed>> */
    public function all(): array
    {
        return Connection::getInstance()->query('SELECT * FROM ' . $this->tasks() . ' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function find(string $code): ?array
    {
        $stmt = Connection::getInstance()->prepare('SELECT * FROM ' . $this->tasks() . ' WHERE code = ?');
        $stmt->execute([$code]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function insert(string $code, string $titleKey, ?string $title, string $script, ?string $params, string $schedule, bool $enabled, int $timeout, ?string $nextRun): void
    {
        $now = self::utc();
        $stmt = Connection::getInstance()->prepare('INSERT INTO ' . $this->tasks() . ' (code, title_key, title, script, params, schedule, is_enabled, timeout_seconds, next_run, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$code, $titleKey, $title, $script, $params, $schedule, $enabled ? 1 : 0, $timeout, $nextRun, $now, $now]);
    }

    public function update(string $code, ?string $title, string $script, ?string $params, string $schedule, bool $enabled, int $timeout, ?string $nextRun): void
    {
        $stmt = Connection::getInstance()->prepare('UPDATE ' . $this->tasks() . ' SET title = ?, script = ?, params = ?, schedule = ?, is_enabled = ?, timeout_seconds = ?, next_run = ?, updated_at = ? WHERE code = ?');
        $stmt->execute([$title, $script, $params, $schedule, $enabled ? 1 : 0, $timeout, $nextRun, self::utc(), $code]);
    }

    public function setEnabled(string $code, bool $enabled, ?string $nextRun): void
    {
        $stmt = Connection::getInstance()->prepare('UPDATE ' . $this->tasks() . ' SET is_enabled = ?, next_run = ?, updated_at = ? WHERE code = ?');
        $stmt->execute([$enabled ? 1 : 0, $nextRun, self::utc(), $code]);
    }

    public function delete(string $code): void
    {
        $pdo = Connection::getInstance();
        $pdo->prepare('DELETE FROM ' . $this->tasks() . ' WHERE code = ?')->execute([$code]);
        $pdo->prepare('DELETE FROM ' . $this->runs() . ' WHERE task_code = ?')->execute([$code]);
    }

    /** "Run now": the manager picks the task up on its next tick. A task that is running already is not asked twice. */
    public function requestRun(string $code): bool
    {
        $stmt = Connection::getInstance()->prepare('UPDATE ' . $this->tasks() . ' SET run_requested = 1 WHERE code = ? AND running_since IS NULL');
        $stmt->execute([$code]);

        return $stmt->rowCount() === 1;
    }

    /** @return array<int,array<string,mixed>> tasks that are due (or were asked to run) and are not running */
    public function due(string $nowUtc, int $limit): array
    {
        $stmt = Connection::getInstance()->prepare(
            'SELECT * FROM ' . $this->tasks() . ' WHERE running_since IS NULL AND (run_requested = 1 OR (is_enabled = 1 AND (next_run IS NULL OR next_run <= ?))) ORDER BY run_requested DESC, next_run, id LIMIT ' . max(1, $limit)
        );
        $stmt->execute([$nowUtc]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function markStarted(string $code, string $nowUtc, ?string $nextRun): void
    {
        $stmt = Connection::getInstance()->prepare('UPDATE ' . $this->tasks() . " SET running_since = ?, last_run = ?, last_status = 'running', run_requested = 0, next_run = ? WHERE code = ?");
        $stmt->execute([$nowUtc, $nowUtc, $nextRun, $code]);
    }

    /** A task that cannot run now (its plugin is off, the script is gone, the schedule is broken): the reason is kept, the schedule moves on. */
    public function markSkipped(string $code, string $status, string $message, ?string $nextRun, bool $disable = false): void
    {
        $stmt = Connection::getInstance()->prepare('UPDATE ' . $this->tasks() . ' SET last_status = ?, last_output = ?, run_requested = 0, next_run = ?, is_enabled = IF(?, 0, is_enabled), updated_at = ? WHERE code = ?');
        $stmt->execute([$status, $message, $nextRun, $disable ? 1 : 0, self::utc(), $code]);
    }

    public function markFinished(string $code, string $finishedUtc, string $status, ?int $exitCode, int $durationMs, string $output): void
    {
        $stmt = Connection::getInstance()->prepare('UPDATE ' . $this->tasks() . ' SET running_since = NULL, last_finished_at = ?, last_status = ?, last_exit_code = ?, last_duration_ms = ?, last_output = ? WHERE code = ?');
        $stmt->execute([$finishedUtc, $status, $exitCode, $durationMs, $output, $code]);
    }

    public function startRun(string $code, string $startedUtc, string $trigger): int
    {
        $pdo = Connection::getInstance();
        $pdo->prepare('INSERT INTO ' . $this->runs() . " (task_code, started_at, status, trigger_type) VALUES (?, ?, 'running', ?)")->execute([$code, $startedUtc, $trigger]);

        return (int) $pdo->lastInsertId();
    }

    public function finishRun(int $runId, string $finishedUtc, string $status, ?int $exitCode, int $durationMs, string $output): void
    {
        $stmt = Connection::getInstance()->prepare('UPDATE ' . $this->runs() . ' SET finished_at = ?, status = ?, exit_code = ?, duration_ms = ?, output = ? WHERE id = ?');
        $stmt->execute([$finishedUtc, $status, $exitCode, $durationMs, $output, $runId]);
    }

    /**
     * Only the manager calls this, and it holds the lock: nothing can be running. Whatever is marked as running was cut off (the server restarted).
     *
     * @return int how many tasks were cut off
     */
    public function recoverInterrupted(): int
    {
        $pdo = Connection::getInstance();
        $now = self::utc();
        $pdo->prepare('UPDATE ' . $this->runs() . " SET status = 'interrupted', finished_at = ? WHERE status = 'running'")->execute([$now]);
        $stmt = $pdo->prepare('UPDATE ' . $this->tasks() . " SET running_since = NULL, last_status = 'interrupted', last_finished_at = ? WHERE running_since IS NOT NULL");
        $stmt->execute([$now]);

        return $stmt->rowCount();
    }

    /** Keeps the log small: the last OK runs, the last failed ones, and nothing failed older than a month. */
    public function pruneRuns(string $code): void
    {
        $pdo = Connection::getInstance();
        $runs = $this->runs();

        foreach ([['status = ?', 'ok', self::OK_KEEP], ['status <> ?', 'ok', self::FAILED_KEEP]] as [$condition, $value, $keep]) {
            $stmt = $pdo->prepare("SELECT id FROM {$runs} WHERE task_code = ? AND {$condition} AND status <> 'running' ORDER BY id DESC LIMIT 1 OFFSET " . ((int) $keep - 1));
            $stmt->execute([$code, $value]);
            $edge = $stmt->fetchColumn();

            if ($edge !== false) {
                $pdo->prepare("DELETE FROM {$runs} WHERE task_code = ? AND {$condition} AND status <> 'running' AND id < ?")->execute([$code, $value, (int) $edge]);
            }
        }

        $pdo->prepare("DELETE FROM {$runs} WHERE task_code = ? AND status NOT IN ('ok', 'running') AND started_at < ?")
            ->execute([$code, self::utc((new \DateTimeImmutable('now'))->modify('-' . self::FAILED_KEEP_DAYS . ' days'))]);
    }

    /** @return array<int,array<string,mixed>> */
    public function history(string $code, int $limit = 30): array
    {
        $stmt = Connection::getInstance()->prepare('SELECT id, started_at, finished_at, duration_ms, status, exit_code, trigger_type, output FROM ' . $this->runs() . ' WHERE task_code = ? ORDER BY id DESC LIMIT ' . max(1, min($limit, 200)));
        $stmt->execute([$code]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** One cron manager at a time: the lock lives as long as this database connection. */
    public function lock(): bool
    {
        $stmt = Connection::getInstance()->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([$this->lockName()]);

        return (int) $stmt->fetchColumn() === 1;
    }

    public function unlock(): void
    {
        $stmt = Connection::getInstance()->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([$this->lockName()]);
        $stmt->fetchColumn();
    }

    private function lockName(): string
    {
        return 'cc_cron_' . substr(md5($this->tasks() . '|' . (string) Connection::getInstance()->query('SELECT DATABASE()')->fetchColumn()), 0, 24);
    }

    private function tasks(): string
    {
        return Connection::getQuotedTableName('cron_tasks');
    }

    private function runs(): string
    {
        return Connection::getQuotedTableName('cron_runs');
    }
}
