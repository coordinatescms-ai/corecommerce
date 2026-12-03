<?php

namespace App\Search;

use App\Models\Product;
use CoreCommerce\Core\Database\Connection;

/**
 * Search over the live tables: every word must be found (AND) in at least one of the fields (OR):
 * product name, SKU of an active variant, brand, category. Nothing is copied into a separate index, so a change made
 * anywhere in the admin or by a plugin is visible at once.
 *
 * Case and accents are ignored by the utf8mb4_unicode_ci collation. LIKE wildcards typed by the visitor are escaped.
 * Ranking (bound parameters, never concatenated): exact name, name starts with the phrase, a word of the name starts
 * with it, name contains it, exact SKU; products in stock go first among equals.
 */
final class DatabaseProductSearch implements ProductSearchInterface
{
    public function search(SearchQuery $query, array $categoryIds, int $perPage): array
    {
        if (!$query->isSearchable()) {
            return ['products' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        }

        $pdo = Connection::getInstance();
        $products = Connection::getQuotedTableName('products');
        [$where, $params] = $this->where($query);

        if ($categoryIds !== []) {
            $ids = array_values(array_map('intval', $categoryIds));
            $where .= ' AND p.category_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = array_merge($params, $ids);
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$products} p WHERE {$where}");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();

        $perPage = max(1, $perPage);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($query->page, $pages);
        [$order, $orderParams] = $this->order($query);

        $stmt = $pdo->prepare("SELECT p.id FROM {$products} p WHERE {$where} ORDER BY {$order} LIMIT " . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
        $stmt->execute(array_merge($params, $orderParams));

        return ['products' => $this->load(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN))), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    public function categoryCounts(SearchQuery $query, int $limit): array
    {
        if (!$query->isSearchable()) {
            return [];
        }

        [$where, $params] = $this->where($query);
        $products = Connection::getQuotedTableName('products');
        $stmt = Connection::getInstance()->prepare(
            "SELECT p.category_id AS id, COUNT(*) AS cnt FROM {$products} p WHERE {$where} AND p.category_id IS NOT NULL
             GROUP BY p.category_id ORDER BY cnt DESC, p.category_id ASC LIMIT " . max(1, $limit)
        );
        $stmt->execute($params);

        return array_map(fn (array $row) => ['id' => (int) $row['id'], 'count' => (int) $row['cnt']], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function suggest(SearchQuery $query, int $limit): array
    {
        if (!$query->isSearchable()) {
            return [];
        }

        $products = Connection::getQuotedTableName('products');
        [$where, $params] = $this->where($query);
        [$order, $orderParams] = $this->order($query);
        $stmt = Connection::getInstance()->prepare("SELECT p.id FROM {$products} p WHERE {$where} ORDER BY {$order} LIMIT " . max(1, $limit));
        $stmt->execute(array_merge($params, $orderParams));

        return $this->load(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function matchingCategoryIds(SearchQuery $query, int $limit): array
    {
        if (!$query->isSearchable()) {
            return [];
        }

        $categories = Connection::getQuotedTableName('categories');
        $clauses = [];
        $params = [];

        foreach ($query->terms as $term) {
            $clauses[] = $this->like('c.name');
            $params[] = $this->contains($term);
        }

        $stmt = Connection::getInstance()->prepare(
            "SELECT c.id FROM {$categories} c WHERE " . implode(' AND ', $clauses) . ' ORDER BY (c.name LIKE ? ESCAPE ' . $this->escape() . ') DESC, c.name ASC LIMIT ' . max(1, $limit)
        );
        $stmt->execute(array_merge($params, [$this->prefix($query->text)]));

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return array{0: string, 1: array<int,string>} */
    private function where(SearchQuery $query): array
    {
        $variants = Connection::getQuotedTableName('product_variants');
        $brands = Connection::getQuotedTableName('brands');
        $categories = Connection::getQuotedTableName('categories');
        $parts = [];
        $params = [];

        foreach ($query->terms as $term) {
            $like = $this->contains($term);
            $parts[] = '(' . $this->like('p.name')
                . " OR EXISTS (SELECT 1 FROM {$variants} v WHERE v.product_id = p.id AND v.is_active = 1 AND " . $this->like('v.sku') . ')'
                . " OR EXISTS (SELECT 1 FROM {$brands} b WHERE b.id = p.brand_id AND " . $this->like('b.name') . ')'
                . " OR EXISTS (SELECT 1 FROM {$categories} c WHERE c.id = p.category_id AND " . $this->like('c.name') . '))';
            array_push($params, $like, $like, $like, $like);
        }

        return [implode(' AND ', $parts), $params];
    }

    /** @return array{0: string, 1: array<int,string>} the ORDER BY and its bound values */
    private function order(SearchQuery $query): array
    {
        $variants = Connection::getQuotedTableName('product_variants');

        return match ($query->sort) {
            'newest' => ['p.id DESC', []],
            'price_asc' => ['p.price ASC, p.id DESC', []],
            'price_desc' => ['p.price DESC, p.id DESC', []],
            'name' => ['p.name ASC, p.id DESC', []],
            default => [
                '(CASE WHEN p.name = ? THEN 100 WHEN p.name LIKE ? ESCAPE ' . $this->escape() . ' THEN 60 WHEN p.name LIKE ? ESCAPE ' . $this->escape() . ' THEN 40 WHEN p.name LIKE ? ESCAPE ' . $this->escape() . ' THEN 25 ELSE 0 END'
                . " + CASE WHEN EXISTS (SELECT 1 FROM {$variants} v WHERE v.product_id = p.id AND v.is_active = 1 AND v.sku = ?) THEN 90 ELSE 0 END"
                . ' + CASE WHEN p.stock > 0 THEN 5 ELSE 0 END) DESC, p.id DESC',
                [$query->text, $this->prefix($query->text), '% ' . $this->escapeLike($query->text) . '%', $this->contains($query->text), $query->text],
            ],
        };
    }

    private function like(string $column): string
    {
        return $column . ' LIKE ? ESCAPE ' . $this->escape();
    }

    /** The ESCAPE character as an SQL literal (one backslash). */
    private function escape(): string
    {
        return "'\\\\'";
    }

    private function contains(string $term): string
    {
        return '%' . $this->escapeLike($term) . '%';
    }

    private function prefix(string $term): string
    {
        return $this->escapeLike($term) . '%';
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * @param int[] $ids
     * @return Product[] in the order of $ids
     */
    private function load(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $byId = [];

        foreach (Product::whereIn('id', $ids)->get() as $product) {
            $byId[(int) $product->id] = $product;
        }

        $ordered = [];

        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return $ordered;
    }
}
