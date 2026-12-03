<?php

namespace App\Inventory;

use CoreCommerce\Core\Database\Connection;

/**
 * Locks the catalogue rows that a stock operation is going to change, always in the same order (SKUs by id, then their products by id).
 * Call it first inside the transaction. Without it two orders for the same goods deadlock: each one takes a shared lock on the SKU while the order
 * lines are written (foreign keys), and then both want to change it.
 */
final class StockLock
{
    /** @param int[] $variantIds */
    public static function variants(array $variantIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $variantIds), fn (int $id): bool => $id > 0)));
        sort($ids);

        if ($ids === []) {
            return;
        }

        $pdo = Connection::getInstance();
        $variants = Connection::getQuotedTableName('product_variants');
        $products = Connection::getQuotedTableName('products');
        $in = implode(',', array_fill(0, count($ids), '?'));

        $stmt = $pdo->prepare("SELECT id, product_id FROM {$variants} WHERE id IN ({$in}) ORDER BY id FOR UPDATE");   // no DISTINCT: MySQL 8 refuses DISTINCT with ORDER BY on a column not in the list
        $stmt->execute($ids);
        $productIds = array_values(array_unique(array_map('intval', array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'product_id'))));
        sort($productIds);

        if ($productIds !== []) {
            $pdo->prepare("SELECT id FROM {$products} WHERE id IN (" . implode(',', array_fill(0, count($productIds), '?')) . ') ORDER BY id FOR UPDATE')->execute($productIds);
        }
    }
}
