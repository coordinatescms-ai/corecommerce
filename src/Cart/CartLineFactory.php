<?php

namespace App\Cart;

use App\Inventory\InventoryInterface;
use App\Services\ProductImageProcessor;
use App\Support\Money;
use CoreCommerce\Core\Database\Connection;

/** Builds the lines of the session cart (name, options, image, current price) from SKU ids and quantities, in a few queries. */
class CartLineFactory
{
    public function __construct(private InventoryInterface $inventory)
    {
    }

    /**
     * SKUs that are no longer sold (deleted, inactive) are left out.
     *
     * @param array<int,int> $quantities variant id => quantity
     * @return array<int,array<string,mixed>> lines in the order of $quantities
     */
    public function lines(array $quantities): array
    {
        $ids = array_values(array_filter(array_map('intval', array_keys($quantities)), fn (int $id): bool => $id > 0));

        if ($ids === []) {
            return [];
        }

        $pdo = Connection::getInstance();
        $variants = Connection::getQuotedTableName('product_variants');
        $products = Connection::getQuotedTableName('products');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            "SELECT v.id, v.product_id, v.sku, v.price, p.name, p.slug, p.description
               FROM {$variants} v JOIN {$products} p ON p.id = v.product_id
              WHERE v.is_active = 1 AND v.id IN ({$in})"
        );
        $stmt->execute($ids);
        $rows = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[(int) $row['id']] = $row;
        }

        $labels = $this->labels(array_keys($rows));
        $images = $this->images(array_values(array_unique(array_map(fn (array $r): int => (int) $r['product_id'], $rows))));
        $lines = [];

        foreach ($quantities as $variantId => $quantity) {
            $row = $rows[(int) $variantId] ?? null;

            if ($row === null) {
                continue;
            }

            $quantity = max(1, min((int) $quantity, CartRepository::MAX_QUANTITY));
            $price = (string) $row['price'];
            $lines[] = [
                'product' => ['id' => (int) $row['product_id'], 'name' => (string) $row['name'], 'slug' => (string) $row['slug'],
                    'description' => (string) ($row['description'] ?? ''), 'price' => $price, 'stock' => $this->inventory->available((int) $row['id'])],
                'variant_id' => (int) $row['id'],
                'sku' => (string) $row['sku'],
                'options' => $labels[(int) $row['id']] ?? [],
                'image' => $images[(int) $row['product_id']] ?? null,
                'quantity' => $quantity,
                'total' => Money::cents($price) * $quantity / 100,
            ];
        }

        return $lines;
    }

    /** @return array<int,string[]> variant id => ["Colour: White", ...] */
    private function labels(array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        $o = Connection::getQuotedTableName('variant_option_values');
        $a = Connection::getQuotedTableName('attributes');
        $v = Connection::getQuotedTableName('attribute_values');
        $stmt = Connection::getInstance()->prepare(
            "SELECT o.variant_id, a.name, v.label FROM {$o} o JOIN {$a} a ON a.id = o.attribute_id JOIN {$v} v ON v.id = o.value_id AND v.attribute_id = o.attribute_id
              WHERE o.variant_id IN (" . implode(',', array_fill(0, count($variantIds), '?')) . ') ORDER BY o.variant_id, o.attribute_id'
        );
        $stmt->execute($variantIds);
        $out = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$variantId, $name, $label]) {
            $out[(int) $variantId][] = $name . ': ' . $label;
        }

        return $out;
    }

    /** @return array<int,string> product id => URL of the main thumbnail */
    private function images(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $table = Connection::getQuotedTableName('product_images');
        $stmt = Connection::getInstance()->prepare(
            "SELECT product_id, filename FROM {$table} WHERE product_id IN (" . implode(',', array_fill(0, count($productIds), '?')) . ') ORDER BY is_main DESC, sort_order, id'
        );
        $stmt->execute($productIds);
        $out = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$productId, $filename]) {
            $out[(int) $productId] ??= ProductImageProcessor::url((string) $filename, 'thumb');
        }

        return $out;
    }
}
