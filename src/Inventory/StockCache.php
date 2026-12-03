<?php

declare(strict_types=1);

namespace App\Inventory;

use CoreCommerce\Core\Database\Connection;

/**
 * The cache of "available" the storefront reads (product_variants.stock, products.stock). The local warehouse refreshes it itself; a driver
 * in which an outside system is the master calls refresh() after it learned a new number. Call it inside the caller's transaction.
 */
final class StockCache
{
    public static function refresh(int $variantId, int $available): void
    {
        $pdo = Connection::getInstance();
        $variants = Connection::getQuotedTableName('product_variants');
        $products = Connection::getQuotedTableName('products');

        $stmt = $pdo->prepare("SELECT product_id FROM {$variants} WHERE id = ?");
        $stmt->execute([$variantId]);
        $productId = $stmt->fetchColumn();

        if ($productId === false) {
            return;
        }

        $pdo->prepare("UPDATE {$variants} SET stock = ? WHERE id = ?")->execute([max(0, $available), $variantId]);
        $pdo->prepare("UPDATE {$products} SET stock = (SELECT COALESCE(SUM(stock), 0) FROM {$variants} WHERE product_id = ? AND is_active = 1) WHERE id = ?")
            ->execute([(int) $productId, (int) $productId]);
    }
}
