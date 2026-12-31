<?php

declare(strict_types=1);

namespace App\Services;

use App\Catalog\FilterQuery;
use App\Models\Product;
use App\Support\Cache\CacheInterface;
use App\Support\Money;
use App\Translation\CatalogTranslator;
use App\Translation\TranslatedColumns;
use App\Translation\TranslationSchema;
use App\Translation\TranslationSql;
use CoreCommerce\Core\Database\Connection;

/**
 * Product search of a category page: filters, counters of the filter widgets, sort and pages.
 *
 * Filters are built STRICTLY from the data that exists (product_facets, products, brands) for the products of the
 * category: a value nobody has is never offered. Inside one filter the values are OR, between filters AND; the counter
 * of a value tells how many products the visitor gets when picking it (the filter itself is not applied to its own counters).
 * A choice filter matches a product when ANY of its SKUs has the value (a product-level match).
 */
class CatalogFilterService
{
    public const PER_PAGE = 24;
    /** How long the filter widgets are kept (the counters may be this late; "Clear cache" in the admin drops them at once). */
    public const FILTERS_TTL = 60;

    /** Without the translation services (null) everything is read in the main language. */
    public function __construct(private CacheInterface $cache, private ?TranslationSql $sql = null, private ?CatalogTranslator $translator = null)
    {
    }

    /**
     * @param int[] $categoryIds
     * @param int $perPage page size (the catalog page asks CatalogLayout for it)
     * @return array{products: Product[], total: int, page: int, pages: int}
     */
    public function search(array $categoryIds, FilterQuery $query, int $perPage = self::PER_PAGE): array
    {
        if ($categoryIds === []) {
            return ['products' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        }

        $pdo = Connection::getInstance();
        $products = Connection::getQuotedTableName('products');
        $defs = $this->definitions($categoryIds);
        [$where, $params] = $this->where($categoryIds, $query, $defs, null);

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$products} p WHERE {$where}");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();

        $perPage = max(1, $perPage);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($query->page, $pages);
        // sorting by name follows the names the visitor sees
        $tp = $this->columns(TranslationSchema::PRODUCT, 'p', 'pt');
        $join = $query->sort === 'name' ? $tp->join() : '';
        $order = match ($query->sort) {
            'price_asc' => 'p.price ASC, p.id DESC',
            'price_desc' => 'p.price DESC, p.id DESC',
            'name' => $tp->col('name') . ' ASC, p.id DESC',
            default => 'p.id DESC',
        };

        $stmt = $pdo->prepare("SELECT p.id FROM {$products} p {$join} WHERE {$where} ORDER BY {$order} LIMIT " . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
        $stmt->execute($params);
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        $byId = [];

        if ($ids !== []) {
            $found = Product::whereIn('id', $ids)->get();
            $found = $this->translator?->models(TranslationSchema::PRODUCT, $found) ?? $found;

            foreach ($found as $product) {
                $byId[(int) $product->id] = $product;
            }
        }

        $ordered = [];

        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return ['products' => $ordered, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * The filter widgets of the category, in display order. The counters take many queries, so the result is kept for
     * FILTERS_TTL seconds per category and per chosen filters (the sort and the page do not change the widgets).
     *
     * @param int[] $categoryIds
     * @return array<int,array<string,mixed>> each has "kind" (price|brand|stock|choice|flag|number) and "key"
     */
    public function filters(array $categoryIds, FilterQuery $query): array
    {
        if ($categoryIds === []) {
            return [];
        }

        $ids = array_values(array_unique(array_map('intval', $categoryIds)));
        sort($ids);
        // the labels are in the visitor's language, so every language has its own entry
        $key = 'catalog_filters.v1.' . sha1((string) json_encode([
            $this->columns(TranslationSchema::BRAND, 'b', 'bt')->locale(), $ids, $query->priceMinCents, $query->priceMaxCents, $query->brands, $query->inStock, $query->choices, $query->flags, $query->numbers,
        ]));

        return $this->cache->remember($key, self::FILTERS_TTL, fn (): array => $this->buildFilters($categoryIds, $query));
    }

    /**
     * @param int[] $categoryIds
     * @return array<int,array<string,mixed>>
     */
    private function buildFilters(array $categoryIds, FilterQuery $query): array
    {

        $pdo = Connection::getInstance();
        $products = Connection::getQuotedTableName('products');
        $facets = Connection::getQuotedTableName('product_facets');
        $brands = Connection::getQuotedTableName('brands');
        $values = Connection::getQuotedTableName('attribute_values');
        $defs = $this->definitions($categoryIds);
        $inCategory = \App\Catalog\ProductCategories::condition($categoryIds);
        $out = [];

        // --- price: the bounds are of the whole category, so the slider does not jump while the visitor narrows the result
        $stmt = $pdo->prepare("SELECT MIN(p.price), MAX(p.price) FROM {$products} p WHERE {$inCategory[0]}");
        $stmt->execute($inCategory[1]);
        [$allMin, $allMax] = $stmt->fetch(\PDO::FETCH_NUM);

        if ($allMin !== null && $allMax !== null && Money::cents((string) $allMin) < Money::cents((string) $allMax)) {
            $out[] = [
                'kind' => 'price',
                'key' => 'price',
                'min' => (int) floor((float) $allMin),
                'max' => (int) ceil((float) $allMax),
                'from' => $query->priceMinCents !== null ? $this->price($query->priceMinCents) : '',
                'to' => $query->priceMaxCents !== null ? $this->price($query->priceMaxCents) : '',
            ];
        }

        // --- brands (offered when the category has at least two)
        $stmt = $pdo->prepare("SELECT COUNT(DISTINCT p.brand_id) FROM {$products} p WHERE {$inCategory[0]} AND p.brand_id IS NOT NULL");
        $stmt->execute($inCategory[1]);

        if ((int) $stmt->fetchColumn() >= 1 || $query->brands !== []) {
            [$where, $params] = $this->where($categoryIds, $query, $defs, 'brand');
            $tb = $this->columns(TranslationSchema::BRAND, 'b', 'bt');
            $stmt = $pdo->prepare(
                "SELECT b.id, {$tb->col('name')} AS name, (SELECT COUNT(*) FROM {$products} p WHERE {$where} AND p.brand_id = b.id) AS cnt
                   FROM {$brands} b {$tb->join()}
                  WHERE b.id IN (SELECT p.brand_id FROM {$products} p WHERE {$inCategory[0]} AND p.brand_id IS NOT NULL)
                  ORDER BY {$tb->col('name')}"
            );
            $stmt->execute(array_merge($params, $inCategory[1]));
            $options = [];

            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $options[] = ['id' => (int) $row['id'], 'label' => (string) $row['name'], 'count' => (int) $row['cnt'], 'checked' => in_array((int) $row['id'], $query->brands, true)];
            }

            if ($options !== []) {
                $out[] = ['kind' => 'brand', 'key' => 'brand', 'options' => $options];
            }
        }

        // --- in stock (offered when the category has products both in and out of stock, or it is already on)
        $stmt = $pdo->prepare("SELECT SUM(p.stock > 0), SUM(p.stock = 0) FROM {$products} p WHERE {$inCategory[0]}");
        $stmt->execute($inCategory[1]);
        [$inStock, $outOfStock] = array_map('intval', $stmt->fetch(\PDO::FETCH_NUM));

        if (($inStock > 0 && $outOfStock > 0) || $query->inStock) {
            [$where, $params] = $this->where($categoryIds, $query, $defs, 'stock');
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$products} p WHERE {$where} AND p.stock > 0");
            $stmt->execute($params);
            $out[] = ['kind' => 'stock', 'key' => 'in_stock', 'count' => (int) $stmt->fetchColumn(), 'checked' => $query->inStock];
        }

        // --- attributes
        foreach ($defs as $def) {
            $id = $def['id'];
            [$where, $params] = $this->where($categoryIds, $query, $defs, 'attr:' . $id);

            if ($def['type'] === 'number') {
                $stmt = $pdo->prepare("SELECT MIN(f.value_number), MAX(f.value_number) FROM {$facets} f JOIN {$products} p ON p.id = f.product_id WHERE {$inCategory[0]} AND f.attribute_id = ?");
                $stmt->execute(array_merge($inCategory[1], [$id]));
                [$min, $max] = $stmt->fetch(\PDO::FETCH_NUM);

                if ($min !== null && (float) $min < (float) $max) {
                    $scale = max(0, min(6, (int) $def['number_scale']));
                    $range = $query->numbers[$id] ?? ['min' => null, 'max' => null];
                    $out[] = [
                        'kind' => 'number', 'key' => 'n' . $id, 'id' => $id, 'label' => $def['name'], 'unit' => $def['unit'],
                        'min' => $this->trim((float) $min, $scale), 'max' => $this->trim((float) $max, $scale),
                        'step' => $scale > 0 ? '0.' . str_repeat('0', $scale - 1) . '1' : '1',
                        'from' => (string) ($range['min'] ?? ''), 'to' => (string) ($range['max'] ?? ''),
                    ];
                }

                continue;
            }

            if ($def['type'] === 'boolean') {
                $stmt = $pdo->prepare("SELECT COUNT(DISTINCT f.product_id) FROM {$facets} f JOIN {$products} p ON p.id = f.product_id WHERE {$inCategory[0]} AND f.attribute_id = ? AND f.value_number = 1");
                $stmt->execute(array_merge($inCategory[1], [$id]));

                if ((int) $stmt->fetchColumn() > 0) {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$products} p WHERE {$where} AND EXISTS (SELECT 1 FROM {$facets} f WHERE f.product_id = p.id AND f.attribute_id = ? AND f.value_number = 1)");
                    $stmt->execute(array_merge($params, [$id]));
                    $out[] = ['kind' => 'flag', 'key' => 'f' . $id, 'id' => $id, 'label' => $def['name'], 'count' => (int) $stmt->fetchColumn(), 'checked' => in_array($id, $query->flags, true)];
                }

                continue;
            }

            // select / multiselect: only the values that the products of the category really have
            $tv = $this->columns(TranslationSchema::ATTRIBUTE_VALUE, 'v', 'vt');
            $stmt = $pdo->prepare(
                "SELECT v.id, {$tv->col('label')} AS label, v.swatch,
                        (SELECT COUNT(*) FROM {$products} p WHERE {$where}
                            AND EXISTS (SELECT 1 FROM {$facets} f WHERE f.product_id = p.id AND f.attribute_id = v.attribute_id AND f.value_id = v.id)) AS cnt
                   FROM {$values} v {$tv->join()}
                  WHERE v.attribute_id = ?
                    AND EXISTS (SELECT 1 FROM {$facets} f JOIN {$products} p ON p.id = f.product_id
                                 WHERE f.attribute_id = v.attribute_id AND f.value_id = v.id AND {$inCategory[0]})
                  ORDER BY v.sort_order, {$tv->col('label')}"
            );
            $stmt->execute(array_merge($params, [$id], $inCategory[1]));
            $selected = $query->choices[$id] ?? [];
            $options = [];

            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $options[] = [
                    'id' => (int) $row['id'], 'label' => (string) $row['label'], 'swatch' => $row['swatch'] !== null ? (string) $row['swatch'] : null,
                    'count' => (int) $row['cnt'], 'checked' => in_array((int) $row['id'], $selected, true),
                ];
            }

            if ($options !== []) {
                $out[] = ['kind' => 'choice', 'key' => 'a' . $id, 'id' => $id, 'label' => $def['name'], 'options' => $options];
            }
        }

        return $out;
    }

    /**
     * Filterable attributes that the products of the categories have (any value).
     *
     * @param int[] $categoryIds
     * @return array<int,array{id: int, name: string, type: string, unit: ?string, number_scale: int}>
     */
    private function definitions(array $categoryIds): array
    {
        static $cache = [];
        $ta = $this->columns(TranslationSchema::ATTRIBUTE, 'a', 'at');
        $cacheKey = implode(',', $categoryIds) . '|' . $ta->locale();

        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $attributes = Connection::getQuotedTableName('attributes');
        $facets = Connection::getQuotedTableName('product_facets');
        $products = Connection::getQuotedTableName('products');
        $in = \App\Catalog\ProductCategories::condition($categoryIds);
        $stmt = Connection::getInstance()->prepare(
            "SELECT a.id, {$ta->col('name')} AS name, a.type, {$ta->col('unit')} AS unit, a.number_scale FROM {$attributes} a {$ta->join()}
              WHERE a.is_filterable = 1
                AND EXISTS (SELECT 1 FROM {$facets} f JOIN {$products} p ON p.id = f.product_id WHERE f.attribute_id = a.id AND {$in[0]})
              ORDER BY a.sort_order, {$ta->col('name')}, a.id"
        );
        $stmt->execute($in[1]);
        $defs = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $defs[(int) $row['id']] = [
                'id' => (int) $row['id'], 'name' => (string) $row['name'], 'type' => (string) $row['type'],
                'unit' => $row['unit'] !== null && $row['unit'] !== '' ? (string) $row['unit'] : null, 'number_scale' => (int) $row['number_scale'],
            ];
        }

        return $cache[$cacheKey] = $defs;
    }

    /**
     * WHERE of the products of the categories with the chosen filters. $skip names a filter that is left out
     * ("price", "brand", "stock", "attr:ID"): the counters of a widget must not depend on its own selection.
     *
     * @param int[] $categoryIds
     * @return array{0: string, 1: array<int,mixed>}
     */
    private function where(array $categoryIds, FilterQuery $q, array $defs, ?string $skip): array
    {
        $facets = Connection::getQuotedTableName('product_facets');
        [$sql, $params] = \App\Catalog\ProductCategories::condition($categoryIds);
        $parts = [$sql];

        if ($skip !== 'price') {
            if ($q->priceMinCents !== null) {
                $parts[] = 'p.price >= ?';
                $params[] = Money::format($q->priceMinCents);
            }

            if ($q->priceMaxCents !== null) {
                $parts[] = 'p.price <= ?';
                $params[] = Money::format($q->priceMaxCents);
            }
        }

        if ($skip !== 'brand' && $q->brands !== []) {
            $in = $this->in('p.brand_id', $q->brands);
            $parts[] = $in[0];
            $params = array_merge($params, $in[1]);
        }

        if ($skip !== 'stock' && $q->inStock) {
            $parts[] = 'p.stock > 0';
        }

        foreach ($q->choices as $attributeId => $valueIds) {
            if ($skip === 'attr:' . $attributeId || !isset($defs[$attributeId]) || !in_array($defs[$attributeId]['type'], ['select', 'multiselect'], true)) {
                continue;
            }

            $in = $this->in('f.value_id', $valueIds);
            $parts[] = "EXISTS (SELECT 1 FROM {$facets} f WHERE f.product_id = p.id AND f.attribute_id = ? AND {$in[0]})";
            $params[] = $attributeId;
            $params = array_merge($params, $in[1]);
        }

        foreach ($q->flags as $attributeId) {
            if ($skip === 'attr:' . $attributeId || !isset($defs[$attributeId]) || $defs[$attributeId]['type'] !== 'boolean') {
                continue;
            }

            $parts[] = "EXISTS (SELECT 1 FROM {$facets} f WHERE f.product_id = p.id AND f.attribute_id = ? AND f.value_number = 1)";
            $params[] = $attributeId;
        }

        foreach ($q->numbers as $attributeId => $range) {
            if ($skip === 'attr:' . $attributeId || !isset($defs[$attributeId]) || $defs[$attributeId]['type'] !== 'number') {
                continue;
            }

            $sql = "EXISTS (SELECT 1 FROM {$facets} f WHERE f.product_id = p.id AND f.attribute_id = ?";
            $params[] = $attributeId;

            if ($range['min'] !== null) {
                $sql .= ' AND f.value_number >= ?';
                $params[] = $range['min'];
            }

            if ($range['max'] !== null) {
                $sql .= ' AND f.value_number <= ?';
                $params[] = $range['max'];
            }

            $parts[] = $sql . ')';
        }

        return [implode(' AND ', $parts), $params];
    }

    private function columns(string $entity, string $alias, string $transAlias): TranslatedColumns
    {
        return $this->sql?->for($entity, $alias, $transAlias) ?? new TranslatedColumns($entity, $alias, $transAlias, null);
    }

    /** @param int[] $ids @return array{0: string, 1: int[]} */
    private function in(string $column, array $ids): array
    {
        $ids = array_values(array_map('intval', $ids));

        return [$column . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids];
    }

    /** 20000 -> "200", 20050 -> "200.5" (what a number input shows). */
    private function price(int $cents): string
    {
        return rtrim(rtrim(Money::format($cents), '0'), '.');
    }

    private function trim(float $value, int $scale): string
    {
        $text = number_format($value, $scale, '.', '');

        return $scale > 0 ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
