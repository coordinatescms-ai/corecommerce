<?php

namespace App\Support\Queue;

use CoreCommerce\Core\Database\Connection;

/**
 * Queue in the shop database (table `jobs`).
 * Pushing is a plain INSERT, so a job pushed inside a transaction (an order) is committed or rolled back
 * together with it: no order without its waybill job and no job for an order that was never saved.
 */
class DatabaseQueue implements QueueInterface
{
    /** A reserved job whose worker died is handed out again after this many seconds. */
    public const RESERVE_TIMEOUT = 300;

    private bool $pushed = false;

    /** True once a job was added during this request (QUEUE_DRIVER=sync runs the worker after the response). */
    public function pushedInThisRequest(): bool
    {
        return $this->pushed;
    }

    public function push(string $type, array $payload, int $delaySeconds = 0, int $maxAttempts = JobBackoff::DEFAULT_ATTEMPTS, string $queue = 'default'): int
    {
        $table = Connection::getQuotedTableName('jobs');
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare("INSERT INTO {$table} (queue, type, payload, max_attempts, available_at) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))");
        $stmt->execute([$queue, $type, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), max(1, $maxAttempts), max(0, $delaySeconds)]);

        // QUEUE_DRIVER=sync runs only the default queue after the response; other queues wait for cron.
        $this->pushed = $this->pushed || $queue === 'default';

        return (int) $pdo->lastInsertId();
    }

    /**
     * Takes the next due job; null when there is none. Two workers can never get the same job:
     * the UPDATE only succeeds for the one that still sees it free.
     *
     * @return array{id:int,type:string,payload:array,attempts:int,max_attempts:int}|null
     */
    public function reserve(string $queue = 'default'): ?array
    {
        $table = Connection::getQuotedTableName('jobs');
        $pdo = Connection::getInstance();
        $select = $pdo->prepare("SELECT id FROM {$table} WHERE queue = ? AND failed_at IS NULL AND available_at <= NOW()
            AND (reserved_at IS NULL OR reserved_at < DATE_SUB(NOW(), INTERVAL " . self::RESERVE_TIMEOUT . " SECOND)) ORDER BY available_at, id LIMIT 5");
        $select->execute([$queue]);

        foreach ($select->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $take = $pdo->prepare("UPDATE {$table} SET reserved_at = NOW(), attempts = attempts + 1 WHERE id = ? AND failed_at IS NULL
                AND (reserved_at IS NULL OR reserved_at < DATE_SUB(NOW(), INTERVAL " . self::RESERVE_TIMEOUT . " SECOND))");
            $take->execute([$id]);

            if ($take->rowCount() !== 1) {
                continue;
            }

            $row = $pdo->query("SELECT id, type, payload, attempts, max_attempts FROM {$table} WHERE id = " . (int) $id)->fetch(\PDO::FETCH_ASSOC);
            $payload = json_decode((string) $row['payload'], true);

            return [
                'id' => (int) $row['id'],
                'type' => (string) $row['type'],
                'payload' => is_array($payload) ? $payload : [],
                'attempts' => (int) $row['attempts'],
                'max_attempts' => (int) $row['max_attempts'],
            ];
        }

        return null;
    }

    public function complete(int $id): void
    {
        $table = Connection::getQuotedTableName('jobs');
        Connection::getInstance()->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
    }

    public function release(int $id, int $delaySeconds, string $error): void
    {
        $table = Connection::getQuotedTableName('jobs');
        Connection::getInstance()->prepare("UPDATE {$table} SET reserved_at = NULL, available_at = DATE_ADD(NOW(), INTERVAL ? SECOND), last_error = ? WHERE id = ?")
            ->execute([max(0, $delaySeconds), mb_substr($error, 0, 500), $id]);
    }

    public function fail(int $id, string $error): void
    {
        $table = Connection::getQuotedTableName('jobs');
        Connection::getInstance()->prepare("UPDATE {$table} SET reserved_at = NULL, failed_at = NOW(), last_error = ? WHERE id = ?")
            ->execute([mb_substr($error, 0, 500), $id]);
    }

    /** @return array{pending:int,failed:int} */
    public function stats(string $queue = 'default'): array
    {
        $table = Connection::getQuotedTableName('jobs');
        $stmt = Connection::getInstance()->prepare("SELECT SUM(failed_at IS NULL), SUM(failed_at IS NOT NULL) FROM {$table} WHERE queue = ?");
        $stmt->execute([$queue]);
        [$pending, $failed] = $stmt->fetch(\PDO::FETCH_NUM);

        return ['pending' => (int) $pending, 'failed' => (int) $failed];
    }
}
