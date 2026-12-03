<?php

namespace App\Support;

use App\Services\SettingsService;

/**
 * Units of measure chosen in the settings. The database always stores kilograms and centimetres;
 * the admin forms show and accept the shop's units and convert at the edge.
 */
class MeasureUnits
{
    public const WEIGHT_KEY = 'general.weight_unit';
    public const DIMENSION_KEY = 'general.dimension_unit';

    /** unit => [factor to the base unit (kg / cm), decimals to show]. The decimals keep a save-without-change round trip exact. */
    public const WEIGHT = ['kg' => [1.0, 3], 'g' => [0.001, 0], 'lb' => [0.45359237, 4], 'oz' => [0.028349523125, 3]];
    public const DIMENSION = ['cm' => [1.0, 2], 'mm' => [0.1, 1], 'm' => [100.0, 4], 'in' => [2.54, 4]];

    /** The next smaller unit of the same system: a size below 1 of the unit is shown in it (0.194 kg → 194 g, 0.5 cm → 5 mm). */
    private const SMALLER = ['kg' => 'g', 'lb' => 'oz', 'm' => 'cm', 'cm' => 'mm'];

    /** Precision and upper limit of the database columns (DECIMAL(10,3) kg, DECIMAL(8,2) cm). */
    private const BASE = ['weight' => [3, 9999999.999], 'dimension' => [2, 999999.99]];

    private ?array $loaded = null;

    public function __construct(private ?SettingsService $settings = null)
    {
    }

    public function weightUnit(): string
    {
        return $this->load()['weight'];
    }

    public function dimensionUnit(): string
    {
        return $this->load()['dimension'];
    }

    /** @return string[] units the person may choose for the kind ('weight' | 'dimension'), the shop's unit first */
    public function unitsOf(string $kind): array
    {
        $all = array_keys($kind === 'weight' ? self::WEIGHT : self::DIMENSION);
        $shop = $kind === 'weight' ? $this->weightUnit() : $this->dimensionUnit();

        return array_values(array_unique([$shop, ...$all]));
    }

    /** @return array<string,array{0: float, 1: int}> unit => [factor to kg / cm, decimals]: the form script converts a typed value when the unit is switched */
    public function table(string $kind): array
    {
        return $kind === 'weight' ? self::WEIGHT : self::DIMENSION;
    }

    public function isUnit(string $kind, string $unit): bool
    {
        return isset($this->table($kind)[$unit]);
    }

    /**
     * The unit a stored size is shown in: the shop's unit, or the next smaller one while the number would be below 1
     * (a buyer reads "194 g", not "0.194 kg"; the same for the admin form).
     */
    public function friendlyUnit(string $kind, mixed $base): string
    {
        $unit = $kind === 'weight' ? $this->weightUnit() : $this->dimensionUnit();

        if ($base === null || $base === '' || (float) $base <= 0) {
            return $unit;
        }

        while (isset(self::SMALLER[$unit]) && round((float) $base / $this->table($kind)[$unit][0], $this->table($kind)[$unit][1]) < 1) {
            $unit = self::SMALLER[$unit];
        }

        return $unit;
    }

    /** Base value (kg / cm) → text in the unit ($unit, or the shop's unit) for the form; '' when not set. */
    public function fromBase(string $kind, mixed $base, ?string $unit = null): string
    {
        if ($base === null || $base === '') {
            return '';
        }

        [$factor, $decimals] = $this->spec($kind, $unit);
        $text = number_format(round((float) $base / $factor, $decimals), $decimals, '.', '');

        return $decimals > 0 ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /**
     * Text typed in the shop's unit → base value with the database precision, or null when it is not a valid size
     * (not a number, zero after rounding or too large).
     */
    public function toBase(string $kind, string $input, ?string $unit = null): ?string
    {
        if (!preg_match('/^\d{1,9}(?:[.,]\d{1,4})?$/', $input)) {
            return null;
        }

        [$factor] = $this->spec($kind, $unit);
        [$scale, $max] = self::BASE[$kind];
        $base = round((float) str_replace(',', '.', $input) * $factor, $scale);

        return $base > 0 && $base <= $max ? number_format($base, $scale, '.', '') : null;
    }

    /** @return array{0: float, 1: int} */
    private function spec(string $kind, ?string $unit = null): array
    {
        $table = $this->table($kind);

        return $table[$unit !== null && isset($table[$unit]) ? $unit : ($kind === 'weight' ? $this->weightUnit() : $this->dimensionUnit())];
    }

    /** @return array{weight: string, dimension: string} */
    private function load(): array
    {
        if ($this->loaded === null) {
            $weight = 'kg';
            $dimension = 'cm';

            try {
                $stored = $this->settings?->all() ?? [];
                $weight = isset(self::WEIGHT[$stored[self::WEIGHT_KEY] ?? '']) ? $stored[self::WEIGHT_KEY] : 'kg';
                $dimension = isset(self::DIMENSION[$stored[self::DIMENSION_KEY] ?? '']) ? $stored[self::DIMENSION_KEY] : 'cm';
            } catch (\Throwable $e) {
                error_log($e->getMessage());
            }

            $this->loaded = ['weight' => $weight, 'dimension' => $dimension];
        }

        return $this->loaded;
    }
}
