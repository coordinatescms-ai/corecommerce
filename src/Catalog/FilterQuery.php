<?php

namespace App\Catalog;

use App\Support\Money;

/**
 * The filters, sort and page chosen by the visitor, parsed from the query string and cleaned.
 * Nothing here trusts the input: unknown keys are dropped, numbers and ids are validated, sizes are limited.
 *
 * Query string:
 *   price_min, price_max   decimal (2 places)
 *   brand[]                brand ids
 *   in_stock=1
 *   a[ATTR][]=VALUE        choice values (select / multiselect)
 *   f[ATTR]=1              boolean attribute "yes"
 *   n[ATTR][min|max]       number attribute range
 *   sort, page
 */
final class FilterQuery
{
    public const SORTS = ['new', 'price_asc', 'price_desc', 'name'];
    private const MAX_ATTRIBUTES = 30;
    private const MAX_VALUES = 100;

    public ?int $priceMinCents = null;
    public ?int $priceMaxCents = null;
    /** @var int[] */
    public array $brands = [];
    public bool $inStock = false;
    /** @var array<int,int[]> attribute id => value ids */
    public array $choices = [];
    /** @var int[] boolean attributes that must be "yes" */
    public array $flags = [];
    /** @var array<int,array{min: ?string, max: ?string}> */
    public array $numbers = [];
    public string $sort = 'new';
    public int $page = 1;

    public static function fromArray(array $get): self
    {
        $q = new self();
        $q->priceMinCents = self::money($get['price_min'] ?? null);
        $q->priceMaxCents = self::money($get['price_max'] ?? null);

        if ($q->priceMinCents !== null && $q->priceMaxCents !== null && $q->priceMinCents > $q->priceMaxCents) {
            [$q->priceMinCents, $q->priceMaxCents] = [$q->priceMaxCents, $q->priceMinCents];
        }

        $q->brands = self::ids($get['brand'] ?? null);
        $q->inStock = ($get['in_stock'] ?? null) === '1';

        foreach (self::array($get['a'] ?? null, self::MAX_ATTRIBUTES) as $attributeId => $values) {
            $attributeId = self::id($attributeId);
            $values = self::ids($values);

            if ($attributeId !== null && $values !== []) {
                $q->choices[$attributeId] = $values;
            }
        }

        foreach (self::array($get['f'] ?? null, self::MAX_ATTRIBUTES) as $attributeId => $value) {
            $attributeId = self::id($attributeId);

            if ($attributeId !== null && $value === '1') {
                $q->flags[] = $attributeId;
            }
        }

        foreach (self::array($get['n'] ?? null, self::MAX_ATTRIBUTES) as $attributeId => $range) {
            $attributeId = self::id($attributeId);

            if ($attributeId === null || !is_array($range)) {
                continue;
            }

            $min = self::number($range['min'] ?? null);
            $max = self::number($range['max'] ?? null);

            if ($min !== null && $max !== null && (float) $min > (float) $max) {
                [$min, $max] = [$max, $min];
            }

            if ($min !== null || $max !== null) {
                $q->numbers[$attributeId] = ['min' => $min, 'max' => $max];
            }
        }

        $sort = $get['sort'] ?? null;
        $q->sort = is_string($sort) && in_array($sort, self::SORTS, true) ? $sort : 'new';

        $page = $get['page'] ?? null;
        $q->page = is_string($page) && ctype_digit($page) && strlen($page) <= 6 && (int) $page > 0 ? (int) $page : 1;

        return $q;
    }

    /** Any filter chosen (sort and page do not count). */
    public function isFiltered(): bool
    {
        return $this->priceMinCents !== null || $this->priceMaxCents !== null || $this->brands !== [] || $this->inStock
            || $this->choices !== [] || $this->flags !== [] || $this->numbers !== [];
    }

    private static function money(mixed $value): ?int
    {
        if (!is_string($value)) {
            return null;
        }

        $value = str_replace(',', '.', trim($value));

        return preg_match('/^\d{1,10}(\.\d{1,2})?$/', $value) ? Money::cents($value) : null;
    }

    private static function number(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = str_replace(',', '.', trim($value));

        return preg_match('/^-?\d{1,12}(\.\d{1,6})?$/', $value) ? $value : null;
    }

    private static function id(mixed $value): ?int
    {
        $value = is_int($value) ? (string) $value : $value;

        return is_string($value) && ctype_digit($value) && strlen($value) <= 18 && (int) $value > 0 ? (int) $value : null;
    }

    /** @return int[] */
    private static function ids(mixed $value): array
    {
        $ids = [];

        foreach (self::array($value, self::MAX_VALUES) as $item) {
            $id = self::id($item);

            if ($id !== null) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    private static function array(mixed $value, int $limit): array
    {
        return is_array($value) ? array_slice($value, 0, $limit, true) : [];
    }
}
