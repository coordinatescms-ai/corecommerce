<?php

declare(strict_types=1);

namespace App\Compare;

use App\Models\Product;
use App\Services\ProductDimensionService;
use App\Services\StorefrontProductService;
use App\Translation\TranslationSchema;
use App\Translation\TranslationSql;
use CoreCommerce\Core\Database\Connection;

/**
 * Builds the comparison table: the products (as storefront cards) and one row per characteristic.
 * A row "differs" when the products do not all have the same value (a missing value counts as a value).
 */
class CompareService
{
    public function __construct(private StorefrontProductService $storefront, private ProductDimensionService $dimensions, private TranslationSql $sql)
    {
    }

    /**
     * @param Product[] $products in the display order
     * @return array{cards: array<int,array<string,mixed>>, rows: array<int,array<string,mixed>>, has_diff: bool}
     */
    public function table(array $products): array
    {
        $ids = array_map(fn (Product $p) => (int) $p->id, $products);
        $cards = $this->storefront->cards($products);
        $brands = $this->brands($products);
        $specs = $this->specs($ids);
        $rows = [];

        // fixed rows: brand and availability
        $rows[] = $this->row('brand', null, null, false, array_map(fn (Product $p) => $brands[(int) $p->brand_id] ?? null, $products));
        $rows[] = $this->row('stock', null, null, true, array_map(fn (Product $p) => (int) $p->stock > 0 ? '1' : '0', $products));

        foreach ($specs['defs'] as $attributeId => $def) {
            $values = [];

            foreach ($ids as $id) {
                $values[] = $specs['values'][$id][$attributeId] ?? null;
            }

            $rows[] = $this->row('attr', $def['name'], $def['group'], $def['boolean'], $values);
        }

        // dimensions: one group at the end, only the fields filled for at least one product
        $dimensionRows = $this->dimensions->compareRows(array_map(static fn (Product $p) => [
            'weight_kg' => $p->weight_kg ?? null,
            'length_cm' => $p->length_cm ?? null,
            'width_cm' => $p->width_cm ?? null,
            'height_cm' => $p->height_cm ?? null,
        ], $products));

        foreach ($dimensionRows as $dimension) {
            $rows[] = $this->row('attr', $dimension['name'], $this->dimensions->groupTitle(), false, $dimension['values']);
        }

        $hasDiff = false;

        foreach ($rows as $row) {
            $hasDiff = $hasDiff || $row['differs'];
        }

        return ['cards' => $cards, 'rows' => $rows, 'has_diff' => $hasDiff];
    }

    /** @param array<int,?string> $values */
    private function row(string $kind, ?string $name, ?string $group, bool $boolean, array $values): array
    {
        $differs = count(array_unique(array_map(static fn ($v) => $v ?? "\0", $values))) > 1;

        return ['kind' => $kind, 'name' => $name, 'group' => $group, 'boolean' => $boolean, 'values' => $values, 'differs' => $differs];
    }

    /** @param Product[] $products @return array<int,string> brand id => name */
    private function brands(array $products): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (Product $p) => $p->brand_id !== null ? (int) $p->brand_id : 0, $products))));

        if ($ids === []) {
            return [];
        }

        $table = Connection::getQuotedTableName('brands');
        $tb = $this->sql->for(TranslationSchema::BRAND, 'b', 'bt');
        $stmt = Connection::getInstance()->prepare("SELECT b.id, {$tb->col('name')} AS name FROM {$table} b {$tb->join()} WHERE b.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    /**
     * Static attributes (specifications) of the products, in one pass.
     *
     * @param int[] $ids
     * @return array{defs: array<int,array{name:string,group:?string,boolean:bool}>, values: array<int,array<int,string>>}
     */
    private function specs(array $ids): array
    {
        if ($ids === []) {
            return ['defs' => [], 'values' => []];
        }

        $pdo = Connection::getInstance();
        $in = implode(',', array_fill(0, count($ids), '?'));
        $bindings = Connection::getQuotedTableName('product_attributes');
        $attributes = Connection::getQuotedTableName('attributes');
        $groups = Connection::getQuotedTableName('attribute_groups');
        $choices = Connection::getQuotedTableName('product_attribute_choices');
        $numbers = Connection::getQuotedTableName('product_attribute_numbers');
        $flags = Connection::getQuotedTableName('product_attribute_flags');
        $values = Connection::getQuotedTableName('attribute_values');

        // No DISTINCT: MySQL refuses DISTINCT together with an ORDER BY column that is not in the select list (error 3065).
        $ta = $this->sql->for(TranslationSchema::ATTRIBUTE, 'a', 'at');
        $tg = $this->sql->for(TranslationSchema::ATTRIBUTE_GROUP, 'g', 'gt');
        $tv = $this->sql->for(TranslationSchema::ATTRIBUTE_VALUE, 'v', 'vt');
        $stmt = $pdo->prepare(
            "SELECT a.id, {$ta->col('name')} AS name, a.type, {$ta->col('unit')} AS unit, a.number_scale, {$tg->col('name')} AS group_name
               FROM {$attributes} a{$ta->join()} LEFT JOIN {$groups} g ON g.id = a.group_id{$tg->join()}
              WHERE a.id IN (SELECT b.attribute_id FROM {$bindings} b WHERE b.product_id IN ({$in}) AND b.role = 'static')
              ORDER BY g.sort_order IS NULL, g.sort_order, {$tg->col('name')}, a.sort_order, {$ta->col('name')}, a.id"
        );
        $stmt->execute($ids);
        $defs = [];
        $meta = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $meta[$id] = $row;
            $defs[$id] = ['name' => (string) $row['name'], 'group' => $row['group_name'] !== null ? (string) $row['group_name'] : null, 'boolean' => $row['type'] === 'boolean'];
        }

        $out = [];

        $choiceStmt = $pdo->prepare("SELECT c.product_id, c.attribute_id, {$tv->col('label')} FROM {$choices} c JOIN {$values} v ON v.id = c.value_id AND v.attribute_id = c.attribute_id{$tv->join()} WHERE c.product_id IN ({$in}) ORDER BY v.sort_order, v.label");
        $choiceStmt->execute($ids);
        $labels = [];

        foreach ($choiceStmt->fetchAll(\PDO::FETCH_NUM) as [$productId, $attributeId, $label]) {
            $labels[(int) $productId][(int) $attributeId][] = (string) $label;
        }

        $numberStmt = $pdo->prepare("SELECT product_id, attribute_id, value FROM {$numbers} WHERE product_id IN ({$in})");
        $numberStmt->execute($ids);
        $numberValues = [];

        foreach ($numberStmt->fetchAll(\PDO::FETCH_NUM) as [$productId, $attributeId, $value]) {
            $numberValues[(int) $productId][(int) $attributeId] = $value;
        }

        $flagStmt = $pdo->prepare("SELECT product_id, attribute_id, value FROM {$flags} WHERE product_id IN ({$in})");
        $flagStmt->execute($ids);
        $flagValues = [];

        foreach ($flagStmt->fetchAll(\PDO::FETCH_NUM) as [$productId, $attributeId, $value]) {
            $flagValues[(int) $productId][(int) $attributeId] = (int) $value;
        }

        // which product has which static attribute bound (only those get a value)
        $boundStmt = $pdo->prepare("SELECT product_id, attribute_id FROM {$bindings} WHERE product_id IN ({$in}) AND role = 'static'");
        $boundStmt->execute($ids);

        foreach ($boundStmt->fetchAll(\PDO::FETCH_NUM) as [$productId, $attributeId]) {
            $productId = (int) $productId;
            $attributeId = (int) $attributeId;
            $def = $meta[$attributeId] ?? null;

            if ($def === null) {
                continue;
            }

            $text = null;

            if ($def['type'] === 'number' && isset($numberValues[$productId][$attributeId])) {
                $scale = max(0, min(6, (int) $def['number_scale']));
                $text = trim(number_format((float) $numberValues[$productId][$attributeId], $scale, '.', '') . ' ' . (string) ($def['unit'] ?? ''));
            } elseif ($def['type'] === 'boolean' && isset($flagValues[$productId][$attributeId])) {
                $text = $flagValues[$productId][$attributeId] === 1 ? '1' : '0';
            } elseif (isset($labels[$productId][$attributeId])) {
                $text = implode(', ', $labels[$productId][$attributeId]);
            }

            if ($text !== null && $text !== '') {
                $out[$productId][$attributeId] = $text;
            }
        }

        return ['defs' => $defs, 'values' => $out];
    }
}
