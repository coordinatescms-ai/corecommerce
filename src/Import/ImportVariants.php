<?php

declare(strict_types=1);

namespace App\Import;

use App\Models\Product;
use App\Services\ProductAttributeService;
use App\Services\ProductOptionService;
use App\Services\VariantService;
use App\Support\Money;
use CoreCommerce\Core\Database\Connection;

/**
 * The rows of one "group" of the product CSV (one row per SKU, the options in the columns opt_<code>) turned into the
 * option part of the product form.
 *
 * The shop does not store a price per SKU: a SKU costs the base price plus the surcharges of its option values. The prices
 * of the file are therefore solved for the base price and the surcharges; prices that cannot be written this way are an
 * error. What the file does not mention stays: the other SKUs, their quantities and prices.
 * Combinations that neither the shop nor the file has are created switched off.
 */
final class ImportVariants
{
    public const PREFIX = 'opt_';

    public function __construct(
        private ProductAttributeService $attributes,
        private ProductOptionService $options,
        private VariantService $variants
    ) {
    }

    /**
     * Writes price, old_price, opt and var into the form input. New option values are created here, so the caller runs
     * this inside a transaction that it rolls back for a check or a row with a mistake.
     *
     * @param array<string,mixed> $input
     * @param list<array{row: array<string,string>, sku: string}> $rows
     * @param array<string,int> $columns opt_ column => attribute id
     * @return array{
     *   errors: list<array{row: int, column: string, code: string, params: array<string,scalar>}>,
     *   warnings: list<array{row: int, column: string, code: string, params: array<string,scalar>}>,
     *   new: list<string>, keys: array<string,int>
     * } keys: combination key => number of the row
     */
    public function apply(array &$input, ?Product $product, array $rows, array $columns): array
    {
        $out = ['errors' => [], 'warnings' => [], 'new' => [], 'keys' => []];
        $fail = static function (int $row, string $column, string $code, array $params = []) use (&$out): void {
            $out['errors'][] = ['row' => $row, 'column' => $column, 'code' => $code, 'params' => $params];
        };

        if ($product !== null && !(int) $product->has_options) {
            $fail(0, 'group', 'import_error_group_simple');

            return $out;
        }

        $definitions = $this->attributes->definitions();
        $columnOf = array_flip($columns);
        $state = $product !== null ? $this->options->load((int) $product->id) : [];
        $variants = $product !== null ? $this->variants->formState((int) $product->id) : [];
        $prices = $product !== null ? $this->prices((int) $product->id) : [];

        // which attributes are the options of this product
        $set = [];

        foreach ($product !== null ? array_keys($state) : [] as $id) {
            $set[$id] = true;
        }

        foreach ($rows as $i => $item) {
            foreach ($columns as $column => $id) {
                if (trim($item['row'][$column] ?? '') === '') {
                    continue;
                }

                if ($product === null) {
                    $set[$id] = true;
                } elseif (!isset($set[$id])) {
                    $fail($i, $column, 'import_error_group_option_set');
                }
            }
        }

        if ($set === []) {
            $fail(0, 'group', 'import_error_group_no_options');
        }

        if ($out['errors'] !== []) {
            return $out;
        }

        ksort($set);
        $bySku = [];

        foreach ($variants as $key => $variant) {
            $bySku[mb_strtolower($variant['sku'], 'UTF-8')] = (string) $key;
        }

        // 1. the combination and the price of every row
        $lines = [];

        foreach ($rows as $i => $item) {
            $row = $item['row'];
            $known = $bySku[mb_strtolower($item['sku'], 'UTF-8')] ?? null;
            $pairs = $known !== null ? $this->pairs($known) : [];

            foreach (array_keys($set) as $id) {
                $column = (string) ($columnOf[$id] ?? '');
                $label = trim(preg_replace('/\s+/u', ' ', (string) ($row[$column] ?? '')) ?? '');

                if ($label === '') {
                    if ($known === null) {
                        $fail($i, $column, 'import_error_variant_value_required');
                    }

                    continue;
                }

                $valueId = $this->attributes->findValue($id, $label);

                if ($known !== null) {
                    if ($valueId !== ($pairs[$id] ?? null)) {
                        $fail($i, $column, 'import_error_variant_combination');
                    }

                    continue;
                }

                if ($valueId === null) {
                    if (mb_strlen($label) > ProductAttributeService::LABEL_MAX || preg_match('/\p{C}/u', $label)) {
                        $fail($i, $column, 'import_error_attribute_value', ['max' => ProductAttributeService::LABEL_MAX]);

                        continue;
                    }

                    $valueId = $this->attributes->addValue($id, $label);
                    $out['new'][] = $definitions[$id]['name'] . ': ' . $label;
                }

                $pairs[$id] = $valueId;
            }

            ksort($pairs);
            $key = $this->key($pairs);

            if (count($pairs) === count($set)) {
                if (isset($out['keys'][$key])) {
                    $fail($i, 'group', 'import_error_variant_duplicate');
                } elseif ($known === null && isset($variants[$key]) && $variants[$key]['active']) {
                    $fail($i, 'sku', 'import_error_variant_exists', ['sku' => $variants[$key]['sku']]);
                }

                $out['keys'][$key] = $i;
            }

            $price = Money::clean(trim($row['price'] ?? ''));

            if ($price !== '' && !preg_match(Money::pattern(2), $price)) {
                $fail($i, 'price', 'error_product_price_invalid');
            } elseif ($price === '' && $known === null) {
                $fail($i, 'price', 'import_error_required');
            }

            $lines[$i] = [
                'key' => $key, 'pairs' => $pairs,
                'price' => $price !== '' && preg_match(Money::pattern(2), $price) ? Money::cents($price) : ($known !== null ? ($prices[$known] ?? 0) : 0),
            ];
        }

        if ($out['errors'] !== []) {
            return $out;
        }

        // 2. the base price and the surcharges
        $base = $product !== null ? Money::cents((string) $product->base_price) : 0;
        $deltas = [];

        foreach ($state as $id => $values) {
            foreach ($values as $valueId => $value) {
                $deltas[$id][$valueId] = ($value['amount'] === '' ? 0 : Money::cents($value['amount'])) * ($value['sign'] === '-' ? -1 : 1);
            }
        }

        $equations = [];

        foreach ($lines as $line) {
            $equations[$line['key']] = ['pairs' => $line['pairs'], 'price' => $line['price']];

            foreach ($line['pairs'] as $id => $valueId) {
                $deltas[$id][$valueId] ??= 0;
            }
        }

        foreach ($variants as $key => $variant) {
            if ($variant['active'] && !isset($equations[$key]) && isset($prices[$key])) {
                $equations[$key] = ['pairs' => $this->pairs((string) $key), 'price' => $prices[$key]];
            }
        }

        $solved = $this->solve($equations, $base, $deltas);

        if ($solved === null) {
            $fail(0, 'price', 'import_error_variant_prices');

            return $out;
        }

        [$base, $deltas] = $solved;

        // a new product: the base is its cheapest SKU, so every surcharge is zero or more
        if ($product === null) {
            foreach ($deltas as $id => $values) {
                $min = min($values);
                $base += $min;

                foreach ($values as $valueId => $delta) {
                    $deltas[$id][$valueId] = $delta - $min;
                }
            }
        }

        if ($base < 0) {
            $fail(0, 'price', 'import_error_variant_prices');

            return $out;
        }

        // 3. the crossed-out price is one for the product: old price of a SKU = its price + the same amount
        $discount = null;
        $filled = false;

        foreach ($rows as $i => $item) {
            $old = Money::clean(trim($item['row']['old_price'] ?? ''));

            if ($old === '') {
                continue;
            }

            if (preg_match('/^[0.]+$/', $old)) {
                $amount = 0;
            } elseif (!preg_match(Money::pattern(2), $old) || Money::cents($old) <= $lines[$i]['price']) {
                $fail($i, 'old_price', 'import_error_variant_old_price');

                continue;
            } else {
                $amount = Money::cents($old) - $lines[$i]['price'];
            }

            if ($filled && $amount !== $discount) {
                $fail($i, 'old_price', 'import_error_variant_old_price');
            }

            $filled = true;
            $discount = $amount;
        }

        $stored = $product !== null && $product->base_old_price !== null ? Money::cents((string) $product->base_old_price) : null;

        if ($filled) {
            $baseOld = $discount > 0 ? $base + $discount : null;
        } elseif ($stored !== null && $base >= $stored) {
            $baseOld = null;
            $out['warnings'][] = ['row' => 0, 'column' => 'old_price', 'code' => 'import_warn_old_price_cleared', 'params' => []];
        } else {
            $baseOld = $stored;
        }

        $input['price'] = self::amount($base);
        $input['old_price'] = $baseOld !== null ? self::amount($baseOld) : '';

        // 4. the form
        $opt = [];

        foreach ($deltas as $id => $values) {
            $opt[$id] = ['on' => '1', 'values' => []];

            foreach ($values as $valueId => $delta) {
                $opt[$id]['values'][$valueId] = ['on' => '1', 'sign' => $delta < 0 ? '-' : '+', 'amount' => $delta === 0 ? '' : self::amount(abs($delta))];
            }
        }

        $input['opt'] = $opt;
        $input['var'] = [];
        $parsed = $this->options->parse($opt, $this->attributes->definitions());

        if ($this->options->countCombinations($parsed['attrs']) > ProductOptionService::MAX_COMBINATIONS) {
            return $out; // the product form refuses it with its own message
        }

        foreach ($this->options->combinations($parsed['attrs']) as $combo) {
            $key = $combo['key'];
            $variant = $variants[$key] ?? null;
            $data = $variant !== null
                ? ['sku' => $variant['sku'], 'stock' => (string) $variant['stock'], 'active' => $variant['active'] ? '1' : '']
                : ['sku' => '', 'stock' => '0', 'active' => ''];
            $i = $out['keys'][$key] ?? null;

            if ($i !== null) {
                $row = $rows[$i]['row'];

                if ($variant === null || mb_strtolower($variant['sku'], 'UTF-8') !== mb_strtolower($rows[$i]['sku'], 'UTF-8')) {
                    $data['sku'] = $rows[$i]['sku'];
                    $data['active'] = '1';
                }

                if (trim($row['stock'] ?? '') !== '') {
                    $data['stock'] = ProductRowImporter::stock(trim($row['stock']));
                }

                if (Money::clean(trim($row['cost'] ?? '')) !== '') {
                    $data['cost'] = Money::clean(trim($row['cost']));
                }
            }

            $input['var'][$key] = $data;
        }

        return $out;
    }

    /**
     * Finds the corrections of the base price and of the surcharges that give the wanted prices; what the prices do not
     * decide stays as it is. Null = no base price and surcharges give these prices.
     *
     * @param array<string, array{pairs: array<int,int>, price: int}> $equations
     * @param array<int, array<int,int>> $deltas
     * @return array{0: int, 1: array<int, array<int,int>>}|null
     */
    private function solve(array $equations, int $base, array $deltas): ?array
    {
        $unknowns = [null];

        foreach ($deltas as $id => $values) {
            foreach (array_keys($values) as $valueId) {
                $unknowns[] = [$id, $valueId];
            }
        }

        $index = [];

        foreach ($unknowns as $n => $unknown) {
            if ($unknown !== null) {
                $index[$unknown[0]][$unknown[1]] = $n;
            }
        }

        $size = count($unknowns);
        $matrix = [];

        foreach ($equations as $equation) {
            $line = array_fill(0, $size + 1, 0.0);
            $line[0] = 1.0;
            $current = $base;

            foreach ($equation['pairs'] as $id => $valueId) {
                if (!isset($index[$id][$valueId])) {
                    return null;
                }

                $line[$index[$id][$valueId]] = 1.0;
                $current += $deltas[$id][$valueId];
            }

            $line[$size] = (float) ($equation['price'] - $current);
            $matrix[] = $line;
        }

        $original = $matrix;
        $pivots = [];
        $rank = 0;

        for ($column = 0; $column < $size && $rank < count($matrix); $column++) {
            $best = $rank;

            for ($r = $rank + 1; $r < count($matrix); $r++) {
                if (abs($matrix[$r][$column]) > abs($matrix[$best][$column])) {
                    $best = $r;
                }
            }

            if (abs($matrix[$best][$column]) < 1e-9) {
                continue;
            }

            [$matrix[$rank], $matrix[$best]] = [$matrix[$best], $matrix[$rank]];
            $divisor = $matrix[$rank][$column];

            for ($c = $column; $c <= $size; $c++) {
                $matrix[$rank][$c] /= $divisor;
            }

            for ($r = 0; $r < count($matrix); $r++) {
                $factor = $matrix[$r][$column];

                if ($r !== $rank && abs($factor) > 1e-9) {
                    for ($c = $column; $c <= $size; $c++) {
                        $matrix[$r][$c] -= $factor * $matrix[$rank][$c];
                    }
                }
            }

            $pivots[$rank++] = $column;
        }

        $solution = array_fill(0, $size, 0);

        foreach ($pivots as $r => $column) {
            $solution[$column] = (int) round($matrix[$r][$size]);
        }

        // contradicting prices, or a solution in fractions of a cent, do not satisfy the equations
        foreach ($original as $line) {
            $sum = 0;

            for ($c = 0; $c < $size; $c++) {
                $sum += $line[$c] * $solution[$c];
            }

            if (abs($sum - $line[$size]) > 0.5) {
                return null;
            }
        }

        foreach ($unknowns as $n => $unknown) {
            if ($unknown !== null) {
                $deltas[$unknown[0]][$unknown[1]] += $solution[$n];
            }
        }

        return [$base + $solution[0], $deltas];
    }

    /** @return array<string,int> combination key => price in cents */
    private function prices(int $productId): array
    {
        $variants = Connection::getQuotedTableName('product_variants');
        $options = Connection::getQuotedTableName('variant_option_values');
        $stmt = Connection::getInstance()->prepare(
            "SELECT v.id, v.price, o.attribute_id, o.value_id FROM {$variants} v JOIN {$options} o ON o.variant_id = v.id WHERE v.product_id = ? ORDER BY o.attribute_id"
        );
        $stmt->execute([$productId]);
        $keys = [];
        $prices = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$id, $price, $attributeId, $valueId]) {
            $keys[$id][(int) $attributeId] = (int) $valueId;
            $prices[$id] = Money::cents((string) $price);
        }

        $result = [];

        foreach ($keys as $id => $pairs) {
            $result[$this->key($pairs)] = $prices[$id];
        }

        return $result;
    }

    /** @param array<int,int> $pairs attribute id => value id, sorted by attribute id */
    private function key(array $pairs): string
    {
        return implode('|', array_map(static fn (int $id, int $value): string => $id . ':' . $value, array_keys($pairs), $pairs));
    }

    /** @return array<int,int> */
    private function pairs(string $key): array
    {
        $pairs = [];

        foreach (explode('|', $key) as $pair) {
            [$id, $value] = array_map('intval', explode(':', $pair) + [1 => 0]);
            $pairs[$id] = $value;
        }

        return $pairs;
    }

    /** Cents as typed by a person: "12", "12.5" (a currency without decimals must not get "12.00"). */
    private static function amount(int $cents): string
    {
        $text = Money::format($cents);

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
