<?php

namespace App\Wishlist;

use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/** The saved wishlist of a logged-in buyer: product ids only, newest first. Guests have no rows (their list lives in the session). */
class WishlistRepository
{
    public const MAX_ITEMS = 200;

    /** @return int[] product ids, newest first */
    public function ids(int $userId): array
    {
        $table = Connection::getQuotedTableName('wishlist_items');
        $stmt = Connection::getInstance()->prepare("SELECT product_id FROM {$table} WHERE user_id = ? ORDER BY created_at DESC, product_id DESC");
        $stmt->execute([$userId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Adds a product that exists. @return bool false when the product is unknown or the list is full */
    public function add(int $userId, int $productId): bool
    {
        $table = Connection::getQuotedTableName('wishlist_items');
        $products = Connection::getQuotedTableName('products');
        $pdo = Connection::getInstance();

        $has = $pdo->prepare("SELECT 1 FROM {$table} WHERE user_id = ? AND product_id = ?");
        $has->execute([$userId, $productId]);

        if ($has->fetchColumn() !== false) {
            return true;
        }

        $count = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE user_id = ?");
        $count->execute([$userId]);

        if ((int) $count->fetchColumn() >= self::MAX_ITEMS) {
            return false;
        }

        $insert = $pdo->prepare("INSERT IGNORE INTO {$table} (user_id, product_id) SELECT ?, id FROM {$products} WHERE id = ?");
        $insert->execute([$userId, $productId]);

        return $insert->rowCount() > 0;
    }

    public function remove(int $userId, int $productId): void
    {
        $table = Connection::getQuotedTableName('wishlist_items');
        Connection::getInstance()->prepare("DELETE FROM {$table} WHERE user_id = ? AND product_id = ?")->execute([$userId, $productId]);
    }

    public function count(int $userId): int
    {
        $table = Connection::getQuotedTableName('wishlist_items');
        $stmt = Connection::getInstance()->prepare("SELECT COUNT(*) FROM {$table} WHERE user_id = ?");
        $stmt->execute([$userId]);

        return (int) $stmt->fetchColumn();
    }

    /** Adds the guest's products (oldest first, so the order is kept) up to the limit; unknown products are skipped. */
    public function merge(int $userId, array $productIds): void
    {
        TransactionManager::transaction(function () use ($userId, $productIds): void {
            foreach (array_reverse($productIds) as $id) {
                if (!$this->add($userId, (int) $id) && $this->count($userId) >= self::MAX_ITEMS) {
                    break;
                }
            }
        });
    }
}
