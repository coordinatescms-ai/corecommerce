<?php

namespace App\Services;

use App\Models\Product;
use App\Orders\OrderStatus;
use App\Support\Cache\CacheInterface;
use CoreCommerce\Core\Database\Connection;

/**
 * "Bestsellers": the products that are in the largest number of orders (an order counts once however many pieces of the product it holds;
 * the sold quantity only breaks a tie). Cancelled and returned orders do not count, a product that is out of stock is not offered.
 * The ids are kept in the cache for a few minutes, so the home page does not group the order lines at every visit.
 */
class BestsellerService
{
    public const LIMIT = 12;
    public const TTL = 600;

    public function __construct(private CacheInterface $cache)
    {
    }

    /** @return Product[] in the order of the rating; empty while nothing has been sold */
    public function products(int $limit = self::LIMIT): array
    {
        $limit = max(1, min($limit, 48));
        $ids = $this->cache->remember('bestsellers.v1.' . $limit, self::TTL, fn (): array => $this->ids($limit));

        if (!is_array($ids) || $ids === []) {
            return [];
        }

        $byId = [];

        foreach (Product::whereIn('id', array_map('intval', $ids))->get() as $product) {
            $byId[(int) $product->id] = $product;
        }

        $ordered = [];

        foreach ($ids as $id) {
            // a product removed or sold out within the cache time is simply left out
            if (isset($byId[(int) $id]) && (int) $byId[(int) $id]->stock > 0) {
                $ordered[] = $byId[(int) $id];
            }
        }

        return $ordered;
    }

    /** @return int[] */
    public function ids(int $limit): array
    {
        $items = Connection::getQuotedTableName('order_items');
        $orders = Connection::getQuotedTableName('orders');
        $products = Connection::getQuotedTableName('products');
        $skip = [OrderStatus::CANCELLED, OrderStatus::RETURNED];

        $stmt = Connection::getInstance()->prepare(
            "SELECT oi.product_id
             FROM {$items} oi
             JOIN {$orders} o ON o.id = oi.order_id
             JOIN {$products} p ON p.id = oi.product_id
             WHERE o.status NOT IN (" . implode(',', array_fill(0, count($skip), '?')) . ') AND p.stock > 0
             GROUP BY oi.product_id
             ORDER BY COUNT(DISTINCT oi.order_id) DESC, SUM(oi.quantity) DESC, oi.product_id DESC
             LIMIT ' . $limit
        );
        $stmt->execute($skip);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }
}
