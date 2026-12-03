<?php

namespace App\Services;

use App\Orders\OrderStatus;
use App\Support\Cache\CacheInterface;
use CoreCommerce\Core\Database\Connection;

/**
 * "Popular categories" of the home page: the categories whose products are in the largest number of orders
 * (cancelled and returned orders do not count). Only categories that have products in stock are offered;
 * while there are fewer sold categories than the limit, the rest is filled with the categories that have the most products in stock (subcategories included).
 * The ids are cached for a few minutes.
 */
class PopularCategoryService
{
    public const LIMIT = 6;
    public const TTL = 600;

    public function __construct(private CacheInterface $cache, private CategoryCatalog $catalog)
    {
    }

    /** @return array<int,array{name: string, url: string, image: ?string}> cards for _category_cards.twig */
    public function cards(int $limit = self::LIMIT): array
    {
        $limit = max(1, min($limit, 24));
        $ids = $this->cache->remember('popular_categories.v2.' . $limit, self::TTL, fn (): array => $this->ids($limit));
        $cards = [];

        foreach (is_array($ids) ? $ids : [] as $id) {
            $category = $this->catalog->find((int) $id);

            if ($category !== null) {
                $cards[] = ['name' => (string) $category->name, 'url' => $this->catalog->url($category), 'image' => $category->image ?: null];
            }
        }

        return $cards;
    }

    /** @return int[] */
    public function ids(int $limit): array
    {
        $pdo = Connection::getInstance();
        $items = Connection::getQuotedTableName('order_items');
        $orders = Connection::getQuotedTableName('orders');
        $products = Connection::getQuotedTableName('products');
        $skip = [OrderStatus::CANCELLED, OrderStatus::RETURNED];

        $stmt = $pdo->prepare(
            "SELECT p.category_id
             FROM {$items} oi
             JOIN {$orders} o ON o.id = oi.order_id
             JOIN {$products} p ON p.id = oi.product_id
             WHERE p.category_id IS NOT NULL AND o.status NOT IN (" . implode(',', array_fill(0, count($skip), '?')) . ')
               AND EXISTS (SELECT 1 FROM ' . $products . ' s WHERE s.category_id = p.category_id AND s.stock > 0)
             GROUP BY p.category_id
             ORDER BY COUNT(DISTINCT oi.order_id) DESC, SUM(oi.quantity) DESC, p.category_id
             LIMIT ' . $limit
        );
        $stmt->execute($skip);
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        if (count($ids) < $limit) {
            $ids = array_merge($ids, $this->fillByProducts($limit - count($ids), $ids));
        }

        return $ids;
    }

    /**
     * The categories with the most products in stock (a category counts the products of its subcategories too),
     * so a category whose products are all in its subcategories is offered as well.
     *
     * @param int[] $exclude
     * @return int[]
     */
    private function fillByProducts(int $need, array $exclude): array
    {
        $products = Connection::getQuotedTableName('products');
        $direct = Connection::getInstance()->query("SELECT category_id, COUNT(*) FROM {$products} WHERE category_id IS NOT NULL AND stock > 0 GROUP BY category_id")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $totals = [];

        foreach ($this->catalog->roots() as $root) {
            foreach ($this->catalog->descendantIds((int) $root->id) as $id) {
                $sum = 0;

                foreach ($this->catalog->descendantIds($id) as $inner) {
                    $sum += (int) ($direct[$inner] ?? 0);
                }

                if ($sum > 0 && !in_array($id, $exclude, true)) {
                    $totals[$id] = $sum;
                }
            }
        }

        uksort($totals, static fn (int $a, int $b): int => $totals[$b] <=> $totals[$a] ?: $a <=> $b);

        return array_slice(array_keys($totals), 0, $need);
    }
}
