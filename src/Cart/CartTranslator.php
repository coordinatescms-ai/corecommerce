<?php

declare(strict_types=1);

namespace App\Cart;

use App\Translation\TranslationSchema;
use App\Translation\TranslationSql;
use CoreCommerce\Core\Database\Connection;

/**
 * Shows the cart in the visitor's language. The cart itself (session, database) and the order keep the texts of the main
 * language of the shop, so an order is always written in the language of the shop; this class translates a COPY of the
 * lines just before they are shown. Without a language to translate into (main language) the lines come back unchanged.
 * A text without a translation, or a product that is gone, keeps what the cart holds.
 */
final class CartTranslator
{
    public function __construct(private TranslationSql $sql)
    {
    }

    /**
     * Lines of the cart page (App\Cart\CartLineFactory shape).
     *
     * @param array<int,array<string,mixed>> $items
     * @return array<int,array<string,mixed>> same keys, translated copy
     */
    public function cartItems(array $items): array
    {
        if (!$this->active() || $items === []) {
            return $items;
        }

        $products = $this->products(array_map(static fn (array $i): int => (int) ($i['product']['id'] ?? 0), $items));
        $labels = $this->labels(array_map(static fn (array $i): int => (int) ($i['variant_id'] ?? 0), $items));

        foreach ($items as $key => $item) {
            $product = $products[(int) ($item['product']['id'] ?? 0)] ?? null;

            if ($product !== null && isset($item['product'])) {
                $items[$key]['product']['name'] = $product['name'];
                $items[$key]['product']['description'] = $product['description'];
            }

            if (isset($labels[(int) ($item['variant_id'] ?? 0)])) {
                $items[$key]['options'] = $labels[(int) ($item['variant_id'] ?? 0)];
            }
        }

        return $items;
    }

    /**
     * Lines of the checkout (App\Services\CheckoutService::lines shape).
     *
     * @param array<int,array<string,mixed>> $lines
     * @return array<int,array<string,mixed>>
     */
    public function checkoutLines(array $lines): array
    {
        if (!$this->active() || $lines === []) {
            return $lines;
        }

        $products = $this->products(array_map(static fn (array $l): int => (int) ($l['product_id'] ?? 0), $lines));
        $labels = $this->labels(array_map(static fn (array $l): int => (int) ($l['variant_id'] ?? 0), $lines));

        foreach ($lines as $key => $line) {
            $product = $products[(int) ($line['product_id'] ?? 0)] ?? null;

            if ($product !== null) {
                $lines[$key]['name'] = $product['name'];
            }

            if (isset($labels[(int) ($line['variant_id'] ?? 0)])) {
                $lines[$key]['options'] = $labels[(int) ($line['variant_id'] ?? 0)];
            }
        }

        return $lines;
    }

    /**
     * Problems of the checkout ("only 2 of X left"): the product name in their parameters is translated.
     *
     * @param array<int,array{key: string, params: array<string,mixed>}> $problems
     * @param array<int,array<string,mixed>> $lines the untranslated checkout lines the problems speak about
     * @return array<int,array{key: string, params: array<string,mixed>}>
     */
    public function problems(array $problems, array $lines): array
    {
        if (!$this->active() || $problems === []) {
            return $problems;
        }

        $names = [];

        foreach ($this->checkoutLines($lines) as $key => $line) {
            $names[(string) ($lines[$key]['name'] ?? '')] = (string) $line['name'];
        }

        foreach ($problems as $key => $problem) {
            $name = $problem['params']['name'] ?? null;

            if (is_string($name) && isset($names[$name])) {
                $problems[$key]['params']['name'] = $names[$name];
            }
        }

        return $problems;
    }

    private function active(): bool
    {
        return $this->sql->for(TranslationSchema::PRODUCT, 'p', 'pt')->locale() !== null;
    }

    /**
     * @param int[] $ids
     * @return array<int,array{name: string, description: string}>
     */
    private function products(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $tp = $this->sql->for(TranslationSchema::PRODUCT, 'p', 'pt');
        $table = Connection::getQuotedTableName('products');
        $stmt = Connection::getInstance()->prepare(
            "SELECT p.id, {$tp->col('name')} AS name, {$tp->col('description')} AS description FROM {$table} p {$tp->join()}
              WHERE p.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute($ids);
        $out = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['id']] = ['name' => (string) $row['name'], 'description' => (string) ($row['description'] ?? '')];
        }

        return $out;
    }

    /**
     * @param int[] $variantIds
     * @return array<int,string[]> variant id => ["Colour: White", ...]
     */
    private function labels(array $variantIds): array
    {
        $variantIds = array_values(array_unique(array_filter($variantIds, static fn (int $id): bool => $id > 0)));

        if ($variantIds === []) {
            return [];
        }

        $o = Connection::getQuotedTableName('variant_option_values');
        $a = Connection::getQuotedTableName('attributes');
        $v = Connection::getQuotedTableName('attribute_values');
        $ta = $this->sql->for(TranslationSchema::ATTRIBUTE, 'a', 'at');
        $tv = $this->sql->for(TranslationSchema::ATTRIBUTE_VALUE, 'v', 'vt');
        $stmt = Connection::getInstance()->prepare(
            "SELECT o.variant_id, {$ta->col('name')} AS name, {$tv->col('label')} AS label FROM {$o} o
               JOIN {$a} a ON a.id = o.attribute_id{$ta->join()}
               JOIN {$v} v ON v.id = o.value_id AND v.attribute_id = o.attribute_id{$tv->join()}
              WHERE o.variant_id IN (" . implode(',', array_fill(0, count($variantIds), '?')) . ') ORDER BY o.variant_id, o.attribute_id'
        );
        $stmt->execute($variantIds);
        $out = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$variantId, $name, $label]) {
            $out[(int) $variantId][] = $name . ': ' . $label;
        }

        return $out;
    }
}
