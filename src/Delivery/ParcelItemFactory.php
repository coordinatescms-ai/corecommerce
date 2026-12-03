<?php

namespace App\Delivery;

use App\Delivery\Dto\ParcelItem;
use CoreCommerce\Core\Database\Connection;

/** Builds ParcelItem objects (goods with their customs data, weight and size) from checkout lines or from the lines of a stored order. */
final class ParcelItemFactory
{
    /**
     * @param array<int, array{product_id: int, quantity: int, price_cents: int, sku?: ?string, name?: string}> $lines
     * @return ParcelItem[]
     */
    public function fromLines(array $lines): array
    {
        $products = $this->products(array_map(fn (array $l): int => (int) $l['product_id'], $lines));
        $items = [];

        foreach ($lines as $line) {
            $p = $products[(int) $line['product_id']] ?? [];
            $items[] = new ParcelItem(
                (string) ($line['sku'] ?? ''),
                (string) ($line['name'] ?? ($p['name'] ?? '')),
                max(1, (int) $line['quantity']),
                max(0, (int) $line['price_cents']),
                isset($p['weight_kg']) ? (int) round((float) $p['weight_kg'] * 1000) : 0,
                isset($p['length_cm']) ? (float) $p['length_cm'] : null,
                isset($p['width_cm']) ? (float) $p['width_cm'] : null,
                isset($p['height_cm']) ? (float) $p['height_cm'] : null,
                $this->text($p['hs_code'] ?? null),
                $this->text($p['origin_country'] ?? null),
                $this->text($p['customs_description'] ?? null)
            );
        }

        return $items;
    }

    /** @return ParcelItem[] the goods of a stored order (the product's CURRENT customs data is used) */
    public function fromOrder(int $orderId): array
    {
        $table = Connection::getQuotedTableName('order_items');
        $stmt = Connection::getInstance()->prepare("SELECT product_id, sku, name, quantity, price FROM {$table} WHERE order_id = ? ORDER BY id");
        $stmt->execute([$orderId]);
        $lines = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $lines[] = ['product_id' => (int) $row['product_id'], 'sku' => $row['sku'], 'name' => (string) $row['name'],
                'quantity' => (int) $row['quantity'], 'price_cents' => (int) round((float) $row['price'] * 100)];
        }

        return $this->fromLines($lines);
    }

    /** @return array<int, array<string,mixed>> */
    private function products(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        if ($ids === []) {
            return [];
        }

        $table = Connection::getQuotedTableName('products');
        $stmt = Connection::getInstance()->prepare("SELECT id, name, weight_kg, length_cm, width_cm, height_cm, hs_code, origin_country, customs_description FROM {$table} WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $map = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['id']] = $row;
        }

        return $map;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
