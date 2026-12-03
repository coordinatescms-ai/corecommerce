<?php

declare(strict_types=1);

namespace App\Inventory;

use CoreCommerce\Core\Application;
use CoreCommerce\Core\Hooks\HookService;

/**
 * What happened to the stock, told to whoever listens (WMS / ERP / accounting plugins). The core does not know who that is and never waits
 * for the answer: a listener that fails is logged and the operation goes on. The events are raised INSIDE the transaction of the change, so a
 * listener must only do quick database work, best of all put a job in the queue (EventRelay does it): the job is saved together with the
 * change or not at all, and the outside system is called later by the worker.
 *
 *   inventory.movement         (array $movement)   one row of the journal was written. Keys: id, variant_id, sku, type, quantity (signed),
 *                                                  location_id, location_code (null = total), on_hand_after, reserved_after, comment,
 *                                                  reference, user_id
 *   inventory.location_saved   (array $location)   a location was created or changed (keys of stock_locations)
 *   inventory.location_deleted (array $location)   a location was deleted
 *
 * Loop protection: when a driver writes what it received FROM the outside system, it passes a reference that starts with "<driver>:"
 * ("acme-wms:7731"); EventRelay does not send such movements back to that same driver.
 */
final class InventoryEvents
{
    public const MOVEMENT = 'inventory.movement';
    public const LOCATION_SAVED = 'inventory.location_saved';
    public const LOCATION_DELETED = 'inventory.location_deleted';

    /** @param array<string, mixed> $movement */
    public static function movement(array $movement): void
    {
        self::fire(self::MOVEMENT, $movement);
    }

    /** @param array<string, mixed> $location */
    public static function locationSaved(array $location): void
    {
        self::fire(self::LOCATION_SAVED, $location);
    }

    /** @param array<string, mixed> $location */
    public static function locationDeleted(array $location): void
    {
        self::fire(self::LOCATION_DELETED, $location);
    }

    /** True when the movement came from the outside system $driver (its reference starts with "<driver>:"). */
    public static function cameFrom(array $movement, string $driver): bool
    {
        $reference = $movement['reference'] ?? null;

        return is_string($reference) && $driver !== '' && str_starts_with($reference, $driver . ':');
    }

    private static function fire(string $name, mixed ...$args): void
    {
        try {
            Application::getInstance()->make(HookService::class)->do($name, ...$args);
        } catch (\Throwable $e) {
            \App\Logging\Logger::default()->error("Listener of {$name} failed", ['exception' => $e]);
        }
    }
}
