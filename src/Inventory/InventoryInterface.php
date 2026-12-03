<?php

namespace App\Inventory;

/**
 * The ONE place the shop reads and changes the quantity of a SKU.
 *
 * Today the quantity is the column product_variants.stock (ColumnInventory). The future warehouse module
 * (locations, reservations, receipts) implements this interface and is bound in the container instead;
 * product_variants.stock then stays as a cached "available" number kept in sync by that module.
 * Nothing else in the code base writes product_variants.stock.
 */
interface InventoryInterface
{
    /** Quantity available for sale of a SKU. */
    public function available(int $variantId): int;

    /** Quantity physically in stock (available + reserved). Without a warehouse module it equals available(). */
    public function onHand(int $variantId): int;

    /** Sets the on-hand quantity of a SKU (the admin enters it). Call it inside the caller's transaction. */
    public function setQuantity(int $variantId, int $quantity): void;

    /**
     * Total available quantity of the ACTIVE SKUs of a product (the cached products.stock).
     */
    public function totalForProduct(int $productId): int;
}
