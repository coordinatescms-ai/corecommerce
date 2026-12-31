<?php

declare(strict_types=1);

namespace App\Search;

use App\Models\Product;
use App\Translation\TranslatedColumns;
use App\Translation\TranslationSchema;
use App\Translation\TranslationSql;
use CoreCommerce\Core\Database\Connection;

/**
 * Search over the live tables: every word must be found (AND) in at least one of the fields (OR):
 * product name, SKU of an active variant, brand, category. Nothing is copied into a separate index, so a change made
 * anywhere in the admin or by a plugin is visible at once.
 *
 * A visitor who reads the shop in another language finds a product by the translated name of the product, brand or
 * category and still by the main-language one; the relevance and the sorting by name use the translated name.
 *
 * Case and accents are ignored by the utf8mb4_unicode_ci collation. LIKE wildcards typed by the visitor are escaped.
 * Ranking (bound parameters, never concatenated): exact name, name starts with the phrase, a word of the name starts
 * with it, name contains it, exact SKU; products in stock go first among equals.
 */
final class DatabaseProductSearch implements ProductSearchInterface
{
    public function __construct(private ?TranslationSql $translations = null)
    {
    }

    public function search(SearchQuery $query, array $categoryIds, int $perPage): array
    {
        if (!$query->isSearchable()) {
            return ['products' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        }

        $pdo = Connection::getInstance();
        $products = Connection::getQuotedTableName('products');
        [$where, $params] = $this->where($query);

        if ($categoryIds !== []) {
            [$inCategory, $ids] = \App\Catalog\ProductCategories::condition($categoryIds);
            $where .= ' AND ' . $inCategory;
            $params = array_merge($params, $ids);
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$products} p WHERE {$where}");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();

        $perPage = max(1, $perPage);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($query->page, $pages);
        [$order, $orderParams] = $this->order($query);

        $join = $this->productColumns()?->join() ?? '';
        $stmt = $pdo->prepare("SELECT p.id FROM {$products} p{$join} WHERE {$where} ORDER BY {$order} LIMIT " . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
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
            'SELECT x.category_id AS id, COUNT(*) AS cnt FROM ' . \App\Catalog\ProductCategories::links() . " x JOIN {$products} p ON p.id = x.product_id WHERE {$where}
             GROUP BY x.category_id ORDER BY cnt DESC, x.category_id ASC LIMIT " . max(1, $limit)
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
        $join = $this->productColumns()?->join() ?? '';
        $stmt = Connection::getInstance()->prepare("SELECT p.id FROM {$products} p{$join} WHERE {$where} ORDER BY {$order} LIMIT " . max(1, $limit));
        $stmt->execute(array_merge($params, $orderParams));

        return $this->load(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function matchingCategoryIds(SearchQuery $query, int $limit): array
    {
        if (!$query->isSearchable()) {
            return [];
        }

        $categories = Connection::getQuotedTableName('categories');
        $columns = $this->translations?->for(TranslationSchema::CATEGORY, 'c', 'ct');
        $names = ['c.name'];
        $shown = 'c.name';

        if ($columns !== null && $columns->locale() !== null) {
            $shown = $columns->col('name');
            $names[] = $shown;
        }

        $clauses = [];
        $params = [];

        foreach ($query->terms as $term) {
            $clauses[] = '(' . implode(' OR ', array_map(fn (string $name): string => $this->like($name), $names)) . ')';
            array_push($params, ...array_fill(0, count($names), $this->contains($term)));
        }

        $join = $columns?->join() ?? '';
        $stmt = Connection::getInstance()->prepare(
            "SELECT c.id FROM {$categories} c{$join} WHERE " . implode(' AND ', $clauses) . " ORDER BY ({$shown} LIKE ? ESCAPE " . $this->escape() . ") DESC, {$shown} ASC LIMIT " . max(1, $limit)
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

        $locale = $this->productColumns()?->locale();

        foreach ($query->terms as $term) {
            $like = $this->contains($term);
            $translated = '';
            $translatedParams = [];

            if ($locale !== null) {
                foreach ([[TranslationSchema::PRODUCT, 'p.id'], [TranslationSchema::BRAND, 'p.brand_id'], [TranslationSchema::CATEGORY, 'p.category_id']] as [$entity, $link]) {
                    $definition = TranslationSchema::definition($entity);
                    $translated .= ' OR EXISTS (SELECT 1 FROM ' . Connection::getQuotedTableName($definition['translations']) . " x WHERE x.{$definition['key']} = {$link} AND x.locale = ? AND " . $this->like('x.name') . ')';
                    array_push($translatedParams, $locale, $like);
                }
            }

            $parts[] = '(' . $this->like('p.name')
                . " OR EXISTS (SELECT 1 FROM {$variants} v WHERE v.product_id = p.id AND v.is_active = 1 AND " . $this->like('v.sku') . ')'
                . " OR EXISTS (SELECT 1 FROM {$brands} b WHERE b.id = p.brand_id AND " . $this->like('b.name') . ')'
                . " OR EXISTS (SELECT 1 FROM {$categories} c WHERE c.id = p.category_id AND " . $this->like('c.name') . ')'
                . $translated . ')';
            array_push($params, $like, $like, $like, $like, ...$translatedParams);
        }

        return [implode(' AND ', $parts), $params];
    }

    /** @return array{0: string, 1: array<int,string>} the ORDER BY and its bound values */
    private function order(SearchQuery $query): array
    {
        $variants = Connection::getQuotedTableName('product_variants');

        $columns = $this->productColumns();
        $names = ['p.name'];
        $shown = 'p.name';

        if ($columns !== null && $columns->locale() !== null) {
            $shown = $columns->col('name');
            $names[] = $shown;
        }

        return match ($query->sort) {
            'newest' => ['p.id DESC', []],
            'price_asc' => ['p.price ASC, p.id DESC', []],
            'price_desc' => ['p.price DESC, p.id DESC', []],
            'name' => [$shown . ' ASC, p.id DESC', []],
            default => $this->relevance($query, $names, $variants),
        };
    }

    /**
     * The best match among the names a product has (main language and the visitor's), then exact SKU and stock.
     *
     * @param string[] $names SQL expressions of the names
     * @return array{0: string, 1: array<int,string>}
     */
    private function relevance(SearchQuery $query, array $names, string $variants): array
    {
        $scores = [];
        $params = [];

        foreach ($names as $name) {
            $like = $name . ' LIKE ? ESCAPE ' . $this->escape();
            $scores[] = "(CASE WHEN {$name} = ? THEN 100 WHEN {$like} THEN 60 WHEN {$like} THEN 40 WHEN {$like} THEN 25 ELSE 0 END)";
            array_push($params, $query->text, $this->prefix($query->text), '% ' . $this->escapeLike($query->text) . '%', $this->contains($query->text));
        }

        $score = count($scores) === 1 ? $scores[0] : 'GREATEST(' . implode(', ', $scores) . ')';
        $params[] = $query->text;

        return [
            '(' . $score
                . " + CASE WHEN EXISTS (SELECT 1 FROM {$variants} v WHERE v.product_id = p.id AND v.is_active = 1 AND v.sku = ?) THEN 90 ELSE 0 END"
                . ' + CASE WHEN p.stock > 0 THEN 5 ELSE 0 END) DESC, p.id DESC',
            $params,
        ];
    }

    /** Translated product columns of the visitor's language; null when the engine was built without translations. */
    private function productColumns(): ?TranslatedColumns
    {
        return $this->translations?->for(TranslationSchema::PRODUCT, 'p', 'pt');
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
