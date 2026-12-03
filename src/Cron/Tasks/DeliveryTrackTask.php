<?php

namespace App\Cron\Tasks;

use App\Cron\CronTaskInterface;
use App\Delivery\TrackingService;

/** Asks the carriers about waybills that are not final yet: the work of `delivery:track`. */
final class DeliveryTrackTask implements CronTaskInterface
{
    /** @param \Closure():TrackingService $tracking */
    public function __construct(private \Closure $tracking)
    {
    }

    public function code(): string
    {
        return 'delivery_track';
    }
    public function titleKey(): string
    {
        return 'cron_task_delivery_track';
    }
    public function descriptionKey(): string
    {
        return 'cron_task_delivery_track_desc';
    }
    public function defaultSchedule(): string
    {
        return '*/10 * * * *';
    }
    public function defaultTimeout(): int
    {
        return 300;
    }
    public function script(): string
    {
        return 'scripts/cron/delivery_track.php';
    }

    public function run(array $options = []): string
    {
        $stats = ($this->tracking)()->syncDue(max(1, min((int) ($options['limit'] ?? 100), 200)));

        return sprintf('checked: %d, changed: %d, errors: %d, skipped: %d', $stats['checked'], $stats['changed'], $stats['errors'], $stats['skipped']);
    }
}
