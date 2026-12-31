<?php

namespace App\Cron\Tasks;

use App\Cron\CronTaskInterface;
use App\Import\ImportPhotoQueue;
use App\Support\Queue\Worker;

/** Background jobs (waybills and the like): the work of `queue:work`. */
final class QueueWorkTask implements CronTaskInterface
{
    /** @param \Closure():Worker $worker */
    public function __construct(private \Closure $worker)
    {
    }

    public function code(): string
    {
        return 'queue_work';
    }
    public function titleKey(): string
    {
        return 'cron_task_queue_work';
    }
    public function descriptionKey(): string
    {
        return 'cron_task_queue_work_desc';
    }
    public function defaultSchedule(): string
    {
        return '* * * * *';
    }
    public function defaultTimeout(): int
    {
        return 300;
    }
    public function script(): string
    {
        return 'scripts/cron/queue_work.php';
    }

    public function run(array $options = []): string
    {
        $worker = ($this->worker)();
        $stats = $worker->work(max(1, min((int) ($options['limit'] ?? 50), 1000)));

        // Long work (the photos of a CSV import) has its own queue: one slice per run, after the ordinary jobs.
        foreach ($worker->work(1, ImportPhotoQueue::QUEUE) as $key => $count) {
            $stats[$key] += $count;
        }

        return sprintf('done: %d, retried: %d, failed: %d', $stats['done'], $stats['retried'], $stats['failed']);
    }
}
