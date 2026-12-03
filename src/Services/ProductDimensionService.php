<?php

namespace App\Services;

use App\Support\MeasureUnits;
use CoreCommerce\Core\I18n\Translator;

/**
 * Dimensions of the products (weight, length, width, height) as specification rows.
 * Values are converted to the shop's units; a field that is not filled is skipped,
 * so a product without dimensions gets no rows at all.
 */
class ProductDimensionService
{
    /** field => [measure kind, translation key of the label] */
    private const FIELDS = [
        'weight_kg' => ['weight', 'product_weight'],
        'length_cm' => ['dimension', 'product_length'],
        'width_cm' => ['dimension', 'product_width'],
        'height_cm' => ['dimension', 'product_height'],
    ];

    public function __construct(private MeasureUnits $units, private Translator $translator)
    {
    }

    /** Translated title of the specification group. */
    public function groupTitle(): string
    {
        return $this->translator->trans('specs_group_dimensions');
    }

    /**
     * Filled rows of one product.
     *
     * @param array<string,mixed> $row product data with weight_kg, length_cm, width_cm, height_cm
     * @return array<int,array{name: string, value: string, boolean: bool}>
     */
    public function rows(array $row): array
    {
        $out = [];

        foreach ($this->values($row) as $field => $value) {
            if ($value !== null) {
                $out[] = ['name' => $this->label($field), 'value' => $value, 'boolean' => false];
            }
        }

        return $out;
    }

    /**
     * Rows of the comparison: field => ['name' => label, 'values' => [value|null per product]],
     * only the fields filled for at least one product.
     *
     * @param array<int,array<string,mixed>> $productRows
     * @return array<string,array{name: string, values: array<int,?string>}>
     */
    public function compareRows(array $productRows): array
    {
        $out = [];

        foreach (array_keys(self::FIELDS) as $field) {
            $values = [];

            foreach ($productRows as $row) {
                $values[] = $this->values($row)[$field];
            }

            if (array_filter($values, static fn ($v) => $v !== null) !== []) {
                $out[$field] = ['name' => $this->label($field), 'values' => $values];
            }
        }

        return $out;
    }

    /** @return array<string,?string> field => "12.5 kg" | null */
    private function values(array $row): array
    {
        $out = [];

        foreach (self::FIELDS as $field => [$kind]) {
            $raw = $row[$field] ?? null;
            $unit = $this->units->friendlyUnit($kind, $raw);
            $number = ($raw === null || $raw === '' || (float) $raw <= 0) ? '' : $this->units->fromBase($kind, $raw, $unit);
            $out[$field] = $number === '' ? null : trim($number . ' ' . $this->translator->trans('unit_' . $unit));
        }

        return $out;
    }

    private function label(string $field): string
    {
        return $this->translator->trans(self::FIELDS[$field][1]);
    }
}
