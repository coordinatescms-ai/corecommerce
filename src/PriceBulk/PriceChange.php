<?php

namespace App\PriceBulk;

use App\Support\Money;

/**
 * What the manager asked for: which products (all, or categories AND brands) and how to change their prices.
 * Immutable; built from the form by fromInput(), stored in the log of the operation as an array.
 */
final class PriceChange
{
    public const DIRECTIONS = ['decrease', 'increase'];
    public const UNITS = ['percent', 'fixed'];
    public const ROUNDINGS = ['cents', 'integer'];

    /** Largest percentage (hundredths of a percent: 99.99 %) of a decrease; an increase may go to 1000 %. */
    public const MAX_DECREASE_BP = 9999;
    public const MAX_INCREASE_BP = 100000;
    public const MAX_IDS = 2000;

    /**
     * @param int[] $categoryIds all the categories of the selection (the subcategories are already included)
     * @param int[] $brandIds
     * @param int $value hundredths of a percent (unit "percent") or cents (unit "fixed")
     */
    public function __construct(
        public readonly bool $allProducts,
        public readonly array $categoryIds,
        public readonly array $brandIds,
        public readonly string $direction,
        public readonly string $unit,
        public readonly int $value,
        public readonly bool $promo,
        public readonly string $rounding,
    ) {
    }

    /**
     * Validates the form. $expand turns the selected categories into the categories with their subcategories.
     *
     * @param array<string,mixed> $input
     * @param callable(int[]): int[] $expand
     * @return array{change: ?self, errors: array<string,array{0:string,1:array}>} errors: field => [translation key, parameters]
     */
    public static function fromInput(array $input, callable $expand): array
    {
        $errors = [];
        $ids = static function (mixed $raw): array {
            $out = [];

            foreach (is_array($raw) ? $raw : [] as $value) {
                if ((is_string($value) || is_int($value)) && preg_match('/^[1-9]\d{0,17}$/', (string) $value)) {
                    $out[(int) $value] = (int) $value;
                }
            }

            return array_values($out);
        };

        $all = ($input['all'] ?? '') === '1';
        $categories = $all ? [] : $ids($input['categories'] ?? []);
        $brands = $all ? [] : $ids($input['brands'] ?? []);

        if (!$all && $categories === [] && $brands === []) {
            $errors['scope'] = ['price_bulk_error_scope', []];
        }

        if (count($categories) > self::MAX_IDS || count($brands) > self::MAX_IDS) {
            $errors['scope'] = ['price_bulk_error_scope_many', ['max' => self::MAX_IDS]];
        }

        if ($categories !== [] && ($input['children'] ?? '1') === '1' && !isset($errors['scope'])) {
            $categories = $expand($categories);
        }

        $direction = is_string($input['direction'] ?? null) && in_array($input['direction'], self::DIRECTIONS, true) ? $input['direction'] : null;
        $unit = is_string($input['unit'] ?? null) && in_array($input['unit'], self::UNITS, true) ? $input['unit'] : null;
        $rounding = is_string($input['rounding'] ?? null) && in_array($input['rounding'], self::ROUNDINGS, true) ? $input['rounding'] : 'cents';

        if ($direction === null) {
            $errors['direction'] = ['price_bulk_error_direction', []];
        }

        if ($unit === null) {
            $errors['unit'] = ['price_bulk_error_unit', []];
        }

        $raw = Money::clean(is_string($input['value'] ?? null) ? $input['value'] : '');
        $value = 0;

        if (!preg_match(Money::pattern(2), $raw)) {
            $errors['value'] = ['price_bulk_error_value', []];
        } else {
            $value = Money::cents($raw);

            if ($value <= 0) {
                $errors['value'] = ['price_bulk_error_value', []];
            } elseif ($unit === 'percent' && $direction === 'decrease' && $value > self::MAX_DECREASE_BP) {
                $errors['value'] = ['price_bulk_error_percent_decrease', []];
            } elseif ($unit === 'percent' && $direction === 'increase' && $value > self::MAX_INCREASE_BP) {
                $errors['value'] = ['price_bulk_error_percent_increase', ['max' => self::MAX_INCREASE_BP / 100]];
            } elseif ($unit === 'fixed' && $value > Money::MAX_CENTS) {
                $errors['value'] = ['price_bulk_error_value', []];
            }
        }

        if ($errors !== []) {
            return ['change' => null, 'errors' => $errors];
        }

        return ['change' => new self($all, $categories, $brands, (string) $direction, (string) $unit, $value, ($input['promo'] ?? '') === '1', $rounding), 'errors' => []];
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'all' => $this->allProducts, 'categories' => $this->categoryIds, 'brands' => $this->brandIds,
            'direction' => $this->direction, 'unit' => $this->unit, 'value' => $this->value, 'promo' => $this->promo, 'rounding' => $this->rounding,
        ];
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (bool) ($data['all'] ?? false),
            array_map('intval', (array) ($data['categories'] ?? [])),
            array_map('intval', (array) ($data['brands'] ?? [])),
            (string) ($data['direction'] ?? 'decrease'),
            (string) ($data['unit'] ?? 'percent'),
            (int) ($data['value'] ?? 0),
            (bool) ($data['promo'] ?? false),
            (string) ($data['rounding'] ?? 'cents'),
        );
    }
}
