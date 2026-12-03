<?php

namespace App\Inventory;

use CoreCommerce\Core\Database\Connection;

/** Default inventory: the quantity lives in product_variants.stock. */
class ColumnInventory implements InventoryInterface
{
    public function available(int $variantId): int
    {
        $table = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare("SELECT stock FROM {$table} WHERE id = ?");
        $stmt->execute([$variantId]);
        $value = $stmt->fetchColumn();

        return $value === false ? 0 : (int) $value;
    }

    public function onHand(int $variantId): int
    {
        return $this->available($variantId);
    }

    public function setQuantity(int $variantId, int $quantity): void
    {
        $table = Connection::getQuotedTableName('product_variants');
        Connection::getInstance()->prepare("UPDATE {$table} SET stock = ? WHERE id = ?")->execute([max(0, $quantity), $variantId]);
    }

    public function totalForProduct(int $productId): int
    {
        $table = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare("SELECT COALESCE(SUM(stock), 0) FROM {$table} WHERE product_id = ? AND is_active = 1");
        $stmt->execute([$productId]);

        return (int) $stmt->fetchColumn();
    }
}
