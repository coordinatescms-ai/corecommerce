<?php

namespace App\Services;

use App\Inventory\InventoryInterface;
use App\Support\Money;
use CoreCommerce\Core\Database\Connection;

/**
 * SKU (product_variants) of a product: generation from the selected option values, prices, quantities, cached aggregates.
 * Everything here runs inside the caller's transaction.
 *
 * SKU price     = base price     + the sum of the price adjustments of its option values
 * SKU old price = base old price + the same sum (so the discount stays correct), NULL when there is no base old price
 * Quantity: per SKU, written ONLY through InventoryInterface (the warehouse module will replace its implementation).
 * Cache on products: price/old_price = the CHEAPEST active SKU, stock = total of the active SKUs, has_options.
 */
class VariantService
{
    public function __construct(private InventoryInterface $inventory)
    {
    }

    /** On-hand quantity of a SKU (what the product form edits). */
    public function onHand(int $variantId): int
    {
        return $this->inventory->onHand($variantId);
    }

    /**
     * SKU rows of the form of an existing product: combination key => data. The default SKU has the empty key.
     *
     * @return array<string, array{id: int, sku: string, stock: int, active: bool}>
     */
    public function formState(int $productId): array
    {
        $variants = Connection::getQuotedTableName('product_variants');
        $options = Connection::getQuotedTableName('variant_option_values');
        $pdo = Connection::getInstance();

        $pairs = [];
        $stmt = $pdo->prepare("SELECT variant_id, attribute_id, value_id FROM {$options} WHERE product_id = ? ORDER BY attribute_id");
        $stmt->execute([$productId]);

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$variantId, $attributeId, $valueId]) {
            $pairs[(int) $variantId][] = $attributeId . ':' . $valueId;
        }

        $stmt = $pdo->prepare("SELECT id, sku, stock, is_active, options_hash FROM {$variants} WHERE product_id = ? ORDER BY sort_order, id");
        $stmt->execute([$productId]);
        $state = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $key = implode('|', $pairs[(int) $row['id']] ?? []);

            // An archived SKU whose option rows are gone has no key any more: it is not shown.
            if ($key === '' && $row['options_hash'] !== sha1('')) {
                continue;
            }

            $state[$key] = ['id' => (int) $row['id'], 'sku' => (string) $row['sku'], 'stock' => $this->inventory->onHand((int) $row['id']), 'active' => (int) $row['is_active'] === 1];
        }

        return $state;
    }

    /** @return array<string, array{id: int, product_id: int, options_hash: string}> sku (lower case) => owner, for the given codes */
    public function skuOwners(array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        $table = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare("SELECT id, product_id, sku, options_hash FROM {$table} WHERE sku IN (" . implode(',', array_fill(0, count($codes), '?')) . ')');
        $stmt->execute(array_values($codes));
        $owners = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $owners[mb_strtolower((string) $row['sku'], 'UTF-8')] = ['id' => (int) $row['id'], 'product_id' => (int) $row['product_id'], 'options_hash' => (string) $row['options_hash']];
        }

        return $owners;
    }

    /**
     * Brings the SKUs of the product in line with the selected options.
     *
     * @param array<int, array<int, array{delta: int, sort: int}>> $options  attribute id => value id => adjustment (cents); [] = no options
     * @param array<int, array{key: string, hash: string, pairs: array<int, array{0:int,1:int}>, delta: int}> $combos result of ProductOptionService::combinations()
     * @param array<string, array{sku: ?string, stock: int, active: bool}> $rows combination key => data from the form
     * @param int $basePrice cents
     * @param ?int $baseOldPrice cents
     */
    public function sync(int $productId, array $options, array $combos, array $rows, int $basePrice, ?int $baseOldPrice): void
    {
        $pdo = Connection::getInstance();
        $variants = Connection::getQuotedTableName('product_variants');
        $optionRows = Connection::getQuotedTableName('variant_option_values');

        $this->syncOptionBindings($productId, $options);

        // 1. Existing SKUs by their combination.
        $stmt = $pdo->prepare("SELECT id, sku, options_hash FROM {$variants} WHERE product_id = ?");
        $stmt->execute([$productId]);
        $existing = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $existing[(string) $row['options_hash']] = ['id' => (int) $row['id'], 'sku' => (string) $row['sku']];
        }

        $wanted = [];

        foreach ($combos as $combo) {
            $wanted[$combo['hash']] = true;
        }

        // 2. SKUs of combinations that are not sold any more: removed, or - when they are in an order - archived (inactive).
        foreach ($existing as $hash => $variant) {
            if (isset($wanted[$hash])) {
                continue;
            }

            try {
                $pdo->prepare("DELETE FROM {$variants} WHERE id = ?")->execute([$variant['id']]);
            } catch (\PDOException) {
                $pdo->prepare("UPDATE {$variants} SET is_active = 0 WHERE id = ?")->execute([$variant['id']]);
            }
        }

        // 3. Codes that change are first parked, so two SKUs of the product can swap codes.
        $codes = $this->valueCodes($combos);
        $parked = $pdo->prepare("UPDATE {$variants} SET sku = ? WHERE id = ?");

        foreach ($combos as $combo) {
            $row = $rows[$combo['key']] ?? null;
            $variant = $existing[$combo['hash']] ?? null;

            if ($variant !== null && $row !== null && $row['sku'] !== null && strcasecmp($row['sku'], $variant['sku']) !== 0) {
                $parked->execute(['~' . $variant['id'], $variant['id']]);
            }
        }

        // 4. Create / update the SKUs of the wanted combinations.
        $order = 0;

        foreach ($combos as $combo) {
            $row = $rows[$combo['key']] ?? ['sku' => null, 'stock' => 0, 'active' => true];
            $price = Money::format($basePrice + $combo['delta']);
            $oldPrice = $baseOldPrice !== null ? Money::format($baseOldPrice + $combo['delta']) : null;
            $variant = $existing[$combo['hash']] ?? null;

            if ($variant !== null) {
                $id = $variant['id'];
                $sku = $row['sku'] ?? $variant['sku'];
                $pdo->prepare("UPDATE {$variants} SET sku = ?, price = ?, old_price = ?, is_active = ?, sort_order = ? WHERE id = ?")
                    ->execute([$sku, $price, $oldPrice, $row['active'] ? 1 : 0, $order, $id]);
            } else {
                $sku = $row['sku'] ?? $this->freeSku($this->autoSku($productId, $combo, $codes));
                $pdo->prepare("INSERT INTO {$variants} (product_id, sku, options_hash, price, old_price, stock, is_active, sort_order) VALUES (?, ?, ?, ?, ?, 0, ?, ?)")
                    ->execute([$productId, $sku, $combo['hash'], $price, $oldPrice, $row['active'] ? 1 : 0, $order]);
                $id = (int) $pdo->lastInsertId();
            }

            // The option rows are rewritten: it also repairs an archived SKU that is sold again.
            $pdo->prepare("DELETE FROM {$optionRows} WHERE variant_id = ?")->execute([$id]);

            foreach ($combo['pairs'] as [$attributeId, $valueId]) {
                $pdo->prepare("INSERT INTO {$optionRows} (variant_id, product_id, attribute_id, value_id) VALUES (?, ?, ?, ?)")
                    ->execute([$id, $productId, $attributeId, $valueId]);
            }

            $this->inventory->setQuantity($id, $row['stock']);
            $order++;
        }

        $this->refreshAggregates($productId, $options !== [], $basePrice, $baseOldPrice);
    }

    /** Recalculates products.price / old_price / stock / has_options from the SKUs. */
    public function refreshAggregates(int $productId, bool $hasOptions, int $basePrice, ?int $baseOldPrice): void
    {
        $pdo = Connection::getInstance();
        $variants = Connection::getQuotedTableName('product_variants');
        $products = Connection::getQuotedTableName('products');

        $stmt = $pdo->prepare("SELECT price, old_price FROM {$variants} WHERE product_id = ? AND is_active = 1 ORDER BY price ASC, id ASC LIMIT 1");
        $stmt->execute([$productId]);
        $cheapest = $stmt->fetch(\PDO::FETCH_ASSOC);

        // Nothing is sold (all SKUs inactive): the shop shows the base price, the quantity is 0.
        $price = $cheapest !== false ? (string) $cheapest['price'] : Money::format($basePrice);
        $oldPrice = $cheapest !== false ? ($cheapest['old_price'] !== null ? (string) $cheapest['old_price'] : null) : ($baseOldPrice !== null ? Money::format($baseOldPrice) : null);

        $pdo->prepare("UPDATE {$products} SET price = ?, old_price = ?, stock = ?, has_options = ? WHERE id = ?")
            ->execute([$price, $oldPrice, $this->inventory->totalForProduct($productId), $hasOptions ? 1 : 0, $productId]);
    }

    /**
     * Option attributes of the product: role 'option' bindings and the offered values with their adjustments.
     *
     * @param array<int, array<int, array{delta: int, sort: int}>> $options
     */
    private function syncOptionBindings(int $productId, array $options): void
    {
        $pdo = Connection::getInstance();
        $bindings = Connection::getQuotedTableName('product_attributes');
        $offered = Connection::getQuotedTableName('product_option_values');

        $stmt = $pdo->prepare("SELECT attribute_id FROM {$bindings} WHERE product_id = ? AND role = 'option'");
        $stmt->execute([$productId]);
        $current = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        // No longer an option: the binding goes (its offered values and SKU option rows go with it, by ON DELETE CASCADE).
        foreach (array_diff($current, array_keys($options)) as $attributeId) {
            $pdo->prepare("DELETE FROM {$bindings} WHERE product_id = ? AND attribute_id = ?")->execute([$productId, $attributeId]);
        }

        // New option: it was maybe a static attribute of the product (one binding per attribute, the static values go away).
        foreach (array_diff(array_keys($options), $current) as $attributeId) {
            $pdo->prepare("DELETE FROM {$bindings} WHERE product_id = ? AND attribute_id = ?")->execute([$productId, $attributeId]);
            $pdo->prepare("INSERT INTO {$bindings} (product_id, attribute_id, role, sort_order) VALUES (?, ?, 'option', 0)")->execute([$productId, $attributeId]);
        }

        foreach ($options as $attributeId => $values) {
            $pdo->prepare("DELETE FROM {$offered} WHERE product_id = ? AND attribute_id = ?")->execute([$productId, $attributeId]);
            $insert = $pdo->prepare("INSERT INTO {$offered} (product_id, attribute_id, value_id, price_delta, sort_order) VALUES (?, ?, ?, ?, ?)");

            foreach ($values as $valueId => $item) {
                $insert->execute([$productId, $attributeId, $valueId, Money::format($item['delta']), $item['sort']]);
            }
        }
    }

    /** @return array<int,string> value id => code, for the values of the combinations */
    private function valueCodes(array $combos): array
    {
        $ids = [];

        foreach ($combos as $combo) {
            foreach ($combo['pairs'] as [, $valueId]) {
                $ids[$valueId] = $valueId;
            }
        }

        if ($ids === []) {
            return [];
        }

        $table = Connection::getQuotedTableName('attribute_values');
        $stmt = Connection::getInstance()->prepare("SELECT id, code FROM {$table} WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute(array_values($ids));

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    /** "SKU-12" for the default SKU, "SKU-12-BLACK-M" for a combination (value codes). */
    private function autoSku(int $productId, array $combo, array $codes): string
    {
        $parts = ['SKU', (string) $productId];

        foreach ($combo['pairs'] as [, $valueId]) {
            $parts[] = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) ($codes[$valueId] ?? $valueId)) ?? '') ?: (string) $valueId;
        }

        return substr(implode('-', $parts), 0, 64);
    }

    /** The first free SKU: the base, then base-2, base-3 ... (the unique index decides what is free). */
    private function freeSku(string $base): string
    {
        $table = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare("SELECT 1 FROM {$table} WHERE sku = ? LIMIT 1");
        $sku = $base;

        for ($i = 2; ; $i++) {
            $stmt->execute([$sku]);

            if ($stmt->fetchColumn() === false) {
                return $sku;
            }

            $suffix = '-' . $i;
            $sku = substr($base, 0, 64 - strlen($suffix)) . $suffix;
        }
    }
}
