<?php

declare(strict_types=1);

namespace App\Inventory;

/**
 * The contract of a stock keeper: the ONE thing a warehouse plugin (WMS, ERP, a market-specific system) implements to take over the stock.
 *
 * Adapter pattern: the shop (cart, checkout, orders, the admin) only knows this interface. The built-in driver "local"
 * (WarehouseInventory) keeps everything in the shop database. A plugin registers its own driver in InventoryDriverRegistry and the owner
 * switches to it with ONE line of the configuration (INVENTORY_DRIVER=code, config 'inventory.driver'); nothing else changes.
 *
 * Two ways to write an adapter:
 *   1. The shop stays the master. Extend LocalInventoryDecorator (everything works as before) and only mirror the changes to the outside
 *      system: listen to InventoryEvents::MOVEMENT (see EventRelay: it puts the work in the job queue, so a slow outside system never slows an order).
 *   2. The outside system is the master. Implement the methods yourself, ask the outside system, and keep the cache of "available"
 *      (product_variants.stock) fresh with StockCache::refresh(). Throw StockException (a translation key) to refuse an operation.
 *
 * Rules every driver follows:
 *   - Quantities are positive integers; a refused operation throws StockException and changes nothing.
 *   - Every change is told through InventoryEvents::movement() (the local driver does it for you).
 *   - $locationId null = "the driver chooses" (receipts go to the default location, sales and write-offs are taken by priority).
 *   - A driver that has no locations returns an empty capability list and ignores $locationId.
 */
interface InventoryProviderInterface extends InventoryInterface
{
    public const CAP_LOCATIONS = 'locations';
    public const CAP_RESERVATIONS = 'reservations';
    public const CAP_TRANSFERS = 'transfers';

    /** The code of the driver, as written in the configuration ("local", "acme-wms"). */
    public function driver(): string;

    /** @return list<string> the CAP_* constants the driver supports; the admin hides what is not supported. */
    public function capabilities(): array;

    /** Goods promised to orders that are not shipped yet. */
    public function reserved(int $variantId): int;

    /** Quantity physically in one location. */
    public function onHandAt(int $variantId, int $locationId): int;

    /** Goods received / manual increase. */
    public function receive(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null, ?int $locationId = null): void;

    /** Loss, damage: only free goods, never the reserved ones. */
    public function writeOff(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null, ?int $locationId = null): void;

    /**
     * Sets the counted quantity. With a location: the quantity in that location. Without: the TOTAL (the driver spreads the difference).
     */
    public function correct(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null, ?int $locationId = null): void;

    /** Puts goods aside for an order. Refused when there is not enough free stock. */
    public function reserve(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null): void;

    /** Returns reserved goods to free stock (order cancelled). */
    public function release(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null): void;

    /** Ships reserved goods: on-hand and reserved both drop. Without a location the driver takes the goods by priority. */
    public function sell(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null, ?int $locationId = null): void;

    /** Moves goods from one location to another; the total does not change. */
    public function transfer(int $variantId, int $quantity, int $fromLocationId, int $toLocationId, ?string $comment = null, ?int $userId = null, ?string $reference = null): void;
}
