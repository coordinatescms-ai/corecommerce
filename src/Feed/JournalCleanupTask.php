<?php

declare(strict_types=1);

namespace App\Feed;

use App\Cron\CronTaskInterface;

/** Removes the journal records that are older than the plugin keeps them (the journal of an API can grow fast). */
abstract class JournalCleanupTask implements CronTaskInterface
{
    /** @param \Closure():JournalRepository $logs */
    public function __construct(private \Closure $logs)
    {
    }

    public function defaultSchedule(): string
    {
        return '17 3 * * *';
    }
    public function defaultTimeout(): int
    {
        return 120;
    }
    public function script(): string
    {
        return CronTaskInterface::GENERIC_SCRIPT;
    }

    public function run(array $options = []): string
    {
        return 'journal records deleted: ' . ($this->logs)()->purge();
    }
}
