<?php

namespace App\Cart;

use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * The saved cart of a logged-in buyer: SKU + quantity only. Guests have no rows here (their cart lives in the session).
 * Every real change raises carts.version, so a copy kept elsewhere (another device's session) knows it is old.
 */
class CartRepository
{
    public const MAX_LINES = 100;
    public const MAX_QUANTITY = 9999;

    /** @return array{version:int, items:array<int,int>} items: variant id => quantity, in the order they were added */
    public function find(int $userId): array
    {
        $carts = Connection::getQuotedTableName('carts');
        $items = Connection::getQuotedTableName('cart_items');
        $pdo = Connection::getInstance();
        $version = $this->version($userId);

        if ($version === 0) {
            return ['version' => 0, 'items' => []];
        }

        $stmt = $pdo->prepare("SELECT variant_id, quantity FROM {$items} WHERE user_id = ? ORDER BY id");
        $stmt->execute([$userId]);
        $rows = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$variant, $quantity]) {
            $rows[(int) $variant] = (int) $quantity;
        }

        return ['version' => $version, 'items' => $rows];
    }

    /** Only the version: one cheap query to learn whether the copy in a session is current. 0 = no cart. */
    public function version(int $userId): int
    {
        $carts = Connection::getQuotedTableName('carts');
        $stmt = Connection::getInstance()->prepare("SELECT version FROM {$carts} WHERE user_id = ?");
        $stmt->execute([$userId]);
        $version = $stmt->fetchColumn();

        return $version === false ? 0 : (int) $version;
    }

    /**
     * Makes the saved cart equal to $items; nothing is written when it already is.
     *
     * @param array<int,int> $items variant id => quantity
     * @return int the version after the change
     */
    public function replace(int $userId, array $items): int
    {
        $clean = [];

        foreach ($items as $variantId => $quantity) {
            $variantId = (int) $variantId;
            $quantity = (int) $quantity;

            if ($variantId > 0 && $quantity > 0 && count($clean) < self::MAX_LINES) {
                $clean[$variantId] = min($quantity, self::MAX_QUANTITY);
            }
        }

        $current = $this->find($userId);

        if ($current['version'] > 0 && $current['items'] === $clean) {
            return $current['version'];
        }

        if ($clean === [] && $current['version'] === 0) {
            return 0;     // nothing saved and nothing to save
        }

        $carts = Connection::getQuotedTableName('carts');
        $table = Connection::getQuotedTableName('cart_items');
        $variants = Connection::getQuotedTableName('product_variants');

        return TransactionManager::transaction(function () use ($userId, $clean, $carts, $table, $variants): int {
            $pdo = Connection::getInstance();
            $pdo->prepare("INSERT INTO {$carts} (user_id) VALUES (?) ON DUPLICATE KEY UPDATE version = version + 1")->execute([$userId]);

            if ($clean === []) {
                $pdo->prepare("DELETE FROM {$table} WHERE user_id = ?")->execute([$userId]);
            } else {
                $pdo->prepare("DELETE FROM {$table} WHERE user_id = ? AND variant_id NOT IN (" . implode(',', array_fill(0, count($clean), '?')) . ')')
                    ->execute([$userId, ...array_keys($clean)]);
                // product_id comes from the SKU itself; an unknown SKU simply adds nothing
                $insert = $pdo->prepare(
                    "INSERT INTO {$table} (user_id, product_id, variant_id, quantity) SELECT ?, product_id, id, ? FROM {$variants} WHERE id = ?
                     ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)"
                );

                foreach ($clean as $variantId => $quantity) {
                    $insert->execute([$userId, $quantity, $variantId]);
                }
            }

            return $this->version($userId);
        });
    }

    /** Empties the cart (after an order is placed: call inside the order's transaction). @return int the version after */
    public function clear(int $userId): int
    {
        return $this->replace($userId, []);
    }

    /**
     * Deletes the carts nobody touched for $days days together with their lines (cart_items), and lines left without any cart.
     *
     * @return int number of carts deleted
     */
    public function prune(int $days): int
    {
        $carts = Connection::getQuotedTableName('carts');
        $items = Connection::getQuotedTableName('cart_items');
        $pdo = Connection::getInstance();

        return TransactionManager::transaction(function () use ($pdo, $carts, $items, $days): int {
            $stmt = $pdo->prepare('SELECT NOW() - INTERVAL ? DAY');
            $stmt->execute([max(1, $days)]);
            $cutoff = (string) $stmt->fetchColumn();

            $pdo->prepare("DELETE i FROM {$items} i JOIN {$carts} c ON c.user_id = i.user_id WHERE c.updated_at < ?")->execute([$cutoff]);
            $delete = $pdo->prepare("DELETE FROM {$carts} WHERE updated_at < ?");
            $delete->execute([$cutoff]);
            $deleted = $delete->rowCount();
            // lines that were left behind by the older version of this cleanup
            $pdo->exec("DELETE i FROM {$items} i LEFT JOIN {$carts} c ON c.user_id = i.user_id WHERE c.user_id IS NULL");

            return $deleted;
        });
    }
}
