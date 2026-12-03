<?php

namespace App\Orders;

use CoreCommerce\Core\Application;
use CoreCommerce\Core\Hooks\HookService;

/**
 * What happened to an order, told to whoever listens (modules, plugins). The core does not know who that is and never waits for the answer:
 * a listener that fails is logged and the order goes on. Both events can be raised inside the transaction of the order, so a listener must only
 * do quick database work (for example put a job in the queue): it is saved together with the order or not at all.
 *
 *   order.placed          (int $orderId)                                 a buyer placed the order at the checkout
 *   order.status_changed  (int $orderId, string $from, string $to)       the status of the order changed
 */
final class OrderEvents
{
    public const PLACED = 'order.placed';
    public const STATUS_CHANGED = 'order.status_changed';

    public static function placed(int $orderId): void
    {
        self::fire(self::PLACED, $orderId);
    }

    public static function statusChanged(int $orderId, string $from, string $to): void
    {
        if ($from !== $to) {
            self::fire(self::STATUS_CHANGED, $orderId, $from, $to);
        }
    }

    private static function fire(string $name, mixed ...$args): void
    {
        try {
            Application::getInstance()->make(HookService::class)->do($name, ...$args);
        } catch (\Throwable $e) {
            error_log("Listener of {$name} failed: " . $e->getMessage());
        }
    }
}
