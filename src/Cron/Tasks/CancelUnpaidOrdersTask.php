<?php

namespace App\Cron\Tasks;

use App\Cron\CronTaskInterface;
use App\Payment\AbandonedOrderService;

/**
 * Cancels orders that wait for an online payment for too long and puts their goods back on the shelf.
 * Parameters (JSON, optional): {"hours": 48, "limit": 100}.
 */
final class CancelUnpaidOrdersTask implements CronTaskInterface
{
    public const DEFAULT_HOURS = 48;

    /** @param \Closure():AbandonedOrderService $service */
    public function __construct(private \Closure $service)
    {
    }

    public function code(): string
    {
        return 'orders_cancel_unpaid';
    }
    public function titleKey(): string
    {
        return 'cron_task_orders_cancel_unpaid';
    }
    public function descriptionKey(): string
    {
        return 'cron_task_orders_cancel_unpaid_desc';
    }
    public function defaultSchedule(): string
    {
        return '*/15 * * * *';
    }
    public function defaultTimeout(): int
    {
        return 300;
    }
    public function script(): string
    {
        return 'scripts/cron/orders_cancel_unpaid.php';
    }

    public function run(array $options = []): string
    {
        $hours = max(1, min((int) ($options['hours'] ?? self::DEFAULT_HOURS), 24 * 90));
        $limit = max(1, min((int) ($options['limit'] ?? 100), 1000));
        $r = ($this->service)()->cancelOlderThan($hours, $limit);

        return sprintf('cancelled: %d, paid after the check: %d, postponed: %d (older than %d h)', $r['cancelled'], $r['confirmed'], $r['postponed'], $hours);
    }
}
