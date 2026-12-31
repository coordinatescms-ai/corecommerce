<?php

declare(strict_types=1);

namespace App\Catalog;

use CoreCommerce\Core\Database\Connection;

/**
 * The categories of a product: one main category (products.category_id) and any number of additional ones
 * (product_categories). A product is listed, filtered and counted in all of them. The main one alone decides the
 * breadcrumbs, the comparison, the feeds, the SEO masks and the analytics.
 */
final class ProductCategories
{
    public const MAX = 50;

    /**
     * WHERE condition "the product is in one of these categories". The simple, indexed form is used while none of them
     * has a product through an additional link.
     *
     * @param int[] $categoryIds not empty
     * @return array{0: string, 1: int[]}
     */
    public static function condition(array $categoryIds, string $alias = 'p'): array
    {
        $ids = array_values(array_unique(array_map('intval', $categoryIds)));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $table = Connection::getQuotedTableName('product_categories');
        $stmt = Connection::getInstance()->prepare("SELECT 1 FROM {$table} WHERE category_id IN ({$marks}) LIMIT 1");
        $stmt->execute($ids);

        if ($stmt->fetchColumn() === false) {
            return ["{$alias}.category_id IN ({$marks})", $ids];
        }

        return ["({$alias}.category_id IN ({$marks}) OR {$alias}.id IN (SELECT pc.product_id FROM {$table} pc WHERE pc.category_id IN ({$marks})))", [...$ids, ...$ids]];
    }

    /** A derived table (product_id, category_id) of all links, each pair once. */
    public static function links(): string
    {
        $products = Connection::getQuotedTableName('products');
        $table = Connection::getQuotedTableName('product_categories');

        return "(SELECT id AS product_id, category_id FROM {$products} WHERE category_id IS NOT NULL
                 UNION SELECT product_id, category_id FROM {$table})";
    }

    /** @return array<int,int> category id => number of its products (directly, without subcategories) */
    public static function counts(bool $inStockOnly = false): array
    {
        $products = Connection::getQuotedTableName('products');
        $stock = $inStockOnly ? " JOIN {$products} p ON p.id = x.product_id AND p.stock > 0" : '';
        $rows = Connection::getInstance()
            ->query('SELECT x.category_id, COUNT(*) FROM ' . self::links() . " x{$stock} GROUP BY x.category_id")
            ->fetchAll(\PDO::FETCH_KEY_PAIR);

        return array_map('intval', $rows);
    }

    /** @return int[] the additional categories of a product */
    public static function of(int $productId): array
    {
        $table = Connection::getQuotedTableName('product_categories');
        $stmt = Connection::getInstance()->prepare("SELECT category_id FROM {$table} WHERE product_id = ? ORDER BY category_id");
        $stmt->execute([$productId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Replaces the additional categories; the main one is never stored twice. Call it inside a transaction.
     *
     * @param int[]|null $categoryIds null = keep the stored ones (only the main one is taken out of them)
     */
    public static function save(int $productId, ?array $categoryIds, ?int $mainId): void
    {
        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('product_categories');

        if ($categoryIds === null) {
            if ($mainId !== null) {
                $pdo->prepare("DELETE FROM {$table} WHERE product_id = ? AND category_id = ?")->execute([$productId, $mainId]);
            }

            return;
        }

        $pdo->prepare("DELETE FROM {$table} WHERE product_id = ?")->execute([$productId]);
        $insert = $pdo->prepare("INSERT INTO {$table} (product_id, category_id) VALUES (?, ?)");

        foreach (array_unique($categoryIds) as $categoryId) {
            if ($categoryId !== $mainId) {
                $insert->execute([$productId, $categoryId]);
            }
        }
    }
}
