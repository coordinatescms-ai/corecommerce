<?php

namespace App\Cron\Tasks;

use App\Cron\CronTaskInterface;
use App\Update\UpdateChecker;

/** Asks the update server (or the local folder) once a day whether a newer version exists: the work of `update:check`. Nothing is downloaded or installed. */
final class UpdateCheckTask implements CronTaskInterface
{
    /** @param \Closure():UpdateChecker $checker */
    public function __construct(private \Closure $checker)
    {
    }

    public function code(): string
    {
        return 'update_check';
    }
    public function titleKey(): string
    {
        return 'cron_task_update_check';
    }
    public function descriptionKey(): string
    {
        return 'cron_task_update_check_desc';
    }
    public function defaultSchedule(): string
    {
        return '0 4 * * *';
    }
    public function defaultTimeout(): int
    {
        return 120;
    }
    public function script(): string
    {
        return 'scripts/cron/update_check.php';
    }

    public function run(array $options = []): string
    {
        $result = ($this->checker)()->check();

        if (!$result['ok']) {
            if ($result['error'] === 'updates_error_too_fast') {
                return 'update check: skipped (checked a moment ago)';
            }

            throw new \RuntimeException((string) $result['error']);
        }

        return $result['available'] === null ? 'update check: up to date' : 'update check: version ' . $result['available']['version'] . ' is available';
    }
}
