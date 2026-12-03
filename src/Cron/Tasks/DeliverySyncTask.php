<?php

namespace App\Cron\Tasks;

use App\Cron\CronTaskInterface;
use App\Delivery\DirectoryService;

/** Refreshes the cached carrier directories (cities, branches): the work of `delivery:sync`. */
final class DeliverySyncTask implements CronTaskInterface
{
    /** @param \Closure():DirectoryService $directories */
    public function __construct(private \Closure $directories)
    {
    }

    public function code(): string
    {
        return 'delivery_sync';
    }
    public function titleKey(): string
    {
        return 'cron_task_delivery_sync';
    }
    public function descriptionKey(): string
    {
        return 'cron_task_delivery_sync_desc';
    }
    public function defaultSchedule(): string
    {
        return '0 3 * * *';
    }
    public function defaultTimeout(): int
    {
        return 900;
    }
    public function script(): string
    {
        return 'scripts/cron/delivery_sync.php';
    }

    public function run(array $options = []): string
    {
        $lines = [];

        foreach (($this->directories)()->warm() as $carrier => $kinds) {
            foreach ($kinds as $kind => $count) {
                $lines[] = "{$carrier}/{$kind}: {$count}";
            }
        }

        return $lines === [] ? 'nothing to refresh' : implode("\n", $lines);
    }
}
