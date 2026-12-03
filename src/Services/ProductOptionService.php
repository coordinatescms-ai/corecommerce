<?php

namespace App\Services;

use App\Attributes\AttributeType;
use App\Support\Money;
use CoreCommerce\Core\Database\Connection;

/**
 * OPTIONS of a product: attributes (select / multiselect only) whose values are sold as variants (SKU).
 * Every selected value has a signed price adjustment ("+5.00" adds, "-3.50" subtracts). One combination of values = one SKU.
 *
 * Form field names: opt[ATTR][on] = 1, opt[ATTR][values][VALUE][on] = 1, [sign] = "+" | "-", [amount] = "5,50".
 * Errors are translation keys: "opt_<attr>" (the attribute), "optv_<attr>_<value>" (the adjustment of a value).
 */
class ProductOptionService
{
    public const MAX_COMBINATIONS = 200;

    public function __construct(private ?CurrencyService $currencies = null)
    {
    }

    /**
     * @param array<int, array<string,mixed>> $definitions result of ProductAttributeService::definitions()
     * @return array{
     *   attrs: array<int, array<int, array{delta: int, sort: int}>>,
     *   state: array<int, array<int, array{sign: string, amount: string}>>,
     *   errors: array<string,string>
     * }  attrs: clean selection (attribute id => value id => adjustment in cents); state: what was typed (to show it again)
     */
    public function parse(mixed $input, array $definitions): array
    {
        $attrs = [];
        $state = [];
        $errors = [];
        $input = is_array($input) ? $input : [];

        foreach ($input as $attributeId => $row) {
            if (!is_int($attributeId) || !is_array($row) || ($row['on'] ?? '') !== '1' || !isset($definitions[$attributeId])) {
                continue;
            }

            $definition = $definitions[$attributeId];

            if (!AttributeType::from($definition['type'])->canBeOption()) {
                continue;
            }

            $submitted = is_array($row['values'] ?? null) ? $row['values'] : [];
            $state[$attributeId] = [];
            $order = 0;

            foreach ($definition['values'] as $value) {
                $valueId = $value['id'];
                $item = $submitted[$valueId] ?? null;

                if (!is_array($item) || ($item['on'] ?? '') !== '1') {
                    continue;
                }

                $sign = ($item['sign'] ?? '+') === '-' ? '-' : '+';
                $amount = is_string($item['amount'] ?? null) ? Money::clean($item['amount']) : '';
                $state[$attributeId][$valueId] = ['sign' => $sign, 'amount' => $amount];

                if ($amount !== '' && !preg_match(Money::pattern($this->currencies?->current()->decimals ?? 2), $amount)) {
                    $errors['optv_' . $attributeId . '_' . $valueId] = 'error_product_option_delta_invalid';
                    continue;
                }

                $cents = $amount === '' ? 0 : Money::cents($amount);
                $attrs[$attributeId][$valueId] = ['delta' => $sign === '-' ? -$cents : $cents, 'sort' => $order++];
            }

            // The row stays switched on in the form (state holds the attribute), but nothing can be sold without a value.
            if ($state[$attributeId] === []) {
                $errors['opt_' . $attributeId] = 'error_product_option_values_required';
            }
        }

        ksort($attrs);

        return ['attrs' => $attrs, 'state' => $state, 'errors' => $errors];
    }

    /**
     * Stored option configuration in the shape of parse()['state'] (for the edit form).
     *
     * @return array<int, array<int, array{sign: string, amount: string}>>
     */
    public function load(int $productId): array
    {
        $table = Connection::getQuotedTableName('product_option_values');
        $stmt = Connection::getInstance()->prepare("SELECT attribute_id, value_id, price_delta FROM {$table} WHERE product_id = ? ORDER BY attribute_id, sort_order, value_id");
        $stmt->execute([$productId]);
        $state = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$attributeId, $valueId, $delta]) {
            $cents = Money::cents((string) $delta);
            $state[(int) $attributeId][(int) $valueId] = ['sign' => $cents < 0 ? '-' : '+', 'amount' => $cents === 0 ? '' : Money::format(abs($cents))];
        }

        return $state;
    }

    /** Number of combinations the selection produces (product of the value counts). */
    public function countCombinations(array $attrs): int
    {
        if ($attrs === []) {
            return 1;
        }

        $count = 1;

        foreach ($attrs as $values) {
            $count *= max(0, count($values));

            if ($count > self::MAX_COMBINATIONS * 1000) {
                return $count; // enough: it is over the limit, do not overflow
            }
        }

        return $count;
    }

    /**
     * Cartesian product of the selected values. No options = ONE default combination with the empty key.
     * The key is "attr:value|attr:value" sorted by attribute id; options_hash = sha1(key) (sha1('') for the default).
     *
     * @param array<int, array<int, array{delta: int, sort: int}>> $attrs
     * @return array<int, array{key: string, hash: string, pairs: array<int, array{0: int, 1: int}>, delta: int}>
     */
    public function combinations(array $attrs): array
    {
        $combos = [['pairs' => [], 'delta' => 0]];

        foreach ($attrs as $attributeId => $values) {
            $next = [];

            foreach ($combos as $combo) {
                foreach ($values as $valueId => $item) {
                    $next[] = ['pairs' => [...$combo['pairs'], [$attributeId, $valueId]], 'delta' => $combo['delta'] + $item['delta']];
                }
            }

            $combos = $next;
        }

        return array_map(function (array $combo): array {
            $key = implode('|', array_map(fn (array $pair) => $pair[0] . ':' . $pair[1], $combo['pairs']));

            return ['key' => $key, 'hash' => sha1($key), 'pairs' => $combo['pairs'], 'delta' => $combo['delta']];
        }, $combos);
    }
}
