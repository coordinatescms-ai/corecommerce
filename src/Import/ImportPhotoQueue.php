<?php

declare(strict_types=1);

namespace App\Import;

use App\Cron\CronExpression;
use App\Cron\CronManager;
use App\Cron\CronRepository;
use App\Support\Queue\DatabaseQueue;
use CoreCommerce\Core\Database\Connection;

/**
 * Hands the photo stage of an import over to cron, so the admin may close the page.
 *
 * The job goes into its own queue: only the cron task "queue_work" takes it (one slice per tick), never the web request
 * that pushed it (QUEUE_DRIVER=sync runs the default queue after the response).
 * When cron does not work, nothing is queued and the page loads the photos itself, as long as it stays open.
 */
final class ImportPhotoQueue
{
    public const QUEUE = 'background';
    public const TYPE = 'import.photos';
    /** cron_manager.php runs every minute: after this many silent minutes it is considered stopped. */
    private const HEARTBEAT_MINUTES = 3;
    /** The queue task must be planned to run at least this often, otherwise "in the background" would mean "some day". */
    private const MAX_WAIT_SECONDS = 300;

    public function __construct(private DatabaseQueue $queue, private CronRepository $cron)
    {
    }

    /** True when cron is alive and runs the queue often enough. */
    public function available(): bool
    {
        try {
            $table = Connection::getQuotedTableName('settings');
            $tick = Connection::getInstance()->prepare("SELECT setting_value FROM {$table} WHERE setting_key = ?");
            $tick->execute([CronManager::HEARTBEAT_KEY]);
            $last = (string) $tick->fetchColumn();

            // the heartbeat is stored in UTC
            $seen = $last !== '' ? strtotime($last . ' UTC') : false;

            if ($seen === false || time() - $seen > self::HEARTBEAT_MINUTES * 60) {
                return false;
            }

            $task = $this->cron->find('queue_work');

            if ($task === null || (int) $task['is_enabled'] !== 1) {
                return false;
            }

            $now = new \DateTimeImmutable('now');
            $next = CronExpression::parse((string) $task['schedule'])->next($now);

            return $next !== null && $next->getTimestamp() - $now->getTimestamp() <= self::MAX_WAIT_SECONDS;
        } catch (\Throwable $e) {
            error_log('Product import, cron check: ' . $e->getMessage());

            return false;
        }
    }

    /** Queues the job of the import unless one is already waiting or running. */
    public function ensure(int $importId): void
    {
        $table = Connection::getQuotedTableName('jobs');
        $stmt = Connection::getInstance()->prepare("SELECT 1 FROM {$table} WHERE queue = ? AND type = ? AND payload = ? AND failed_at IS NULL LIMIT 1");
        $stmt->execute([self::QUEUE, self::TYPE, json_encode(['import_id' => $importId])]);

        if ($stmt->fetchColumn() === false) {
            $this->push($importId);
        }
    }

    public function push(int $importId, int $delaySeconds = 0): void
    {
        $this->queue->push(self::TYPE, ['import_id' => $importId], $delaySeconds, queue: self::QUEUE);
    }
}
