<?php

namespace App\Tax;

/**
 * First-level subdivisions (states, provinces, regions) of every country that has them in ISO 3166-2: 200 countries.
 * A region code is the part after the dash ("US-CA" -> "CA"); a "qualified" value keeps the country ("US-CA") so it is unique on its own.
 * Data: src/Tax/data/regions.<locale>.php (generated from the iso-codes dataset); the English file is the master list of codes,
 * the other files only translate names, and a name missing there falls back to English.
 * A country that is not in the catalog has no regions: tax and rules for it work on the whole country.
 */
final class RegionCatalog
{
    private const DEFAULT_LOCALE = 'en';

    /** @var array<string,array<string,array<string,string>>> locale => country => code => name */
    private static array $data = [];

    /** @return array<string,string> code => name (sorted by name for the locale); [] = the country has no regions */
    public static function regions(string $country, string $locale = self::DEFAULT_LOCALE): array
    {
        $codes = self::load(self::DEFAULT_LOCALE)[$country] ?? [];

        if ($codes === []) {
            return [];
        }

        $names = self::load($locale)[$country] ?? [];
        $regions = [];

        foreach ($codes as $code => $english) {
            $regions[(string) $code] = $names[$code] ?? $english;
        }

        self::sort($regions, $locale);

        return $regions;
    }

    public static function hasRegions(string $country): bool
    {
        return isset(self::load(self::DEFAULT_LOCALE)[$country]);
    }

    public static function has(string $country, string $region): bool
    {
        return isset(self::load(self::DEFAULT_LOCALE)[$country][$region]);
    }

    /** "US-CA" -> is it a region of the catalog? */
    public static function isQualified(string $value): bool
    {
        return preg_match('/^([A-Z]{2})-([A-Z0-9]{1,3})$/', $value, $m) === 1 && self::has($m[1], $m[2]);
    }

    /** Name of a region ("California"); the code itself when it is not in the catalog. */
    public static function name(string $country, string $region, string $locale = self::DEFAULT_LOCALE): string
    {
        return self::regions($country, $locale)[$region] ?? $region;
    }

    /** @return string[] countries that have regions in the catalog */
    public static function countries(): array
    {
        return array_map('strval', array_keys(self::load(self::DEFAULT_LOCALE)));
    }

    /** @return array<string,array<string,string>> country => code => name; a missing file = empty */
    private static function load(string $locale): array
    {
        $locale = preg_match('/^[a-z]{2,3}$/', $locale) === 1 ? $locale : self::DEFAULT_LOCALE;

        if (!isset(self::$data[$locale])) {
            $file = __DIR__ . '/data/regions.' . $locale . '.php';
            self::$data[$locale] = is_file($file) ? (require $file) : [];
        }

        return self::$data[$locale];
    }

    /** @param array<string,string> $regions */
    private static function sort(array &$regions, string $locale): void
    {
        if (class_exists(\Collator::class)) {
            $collator = new \Collator($locale);
            $collator->asort($regions);

            return;
        }

        uasort($regions, fn (string $a, string $b): int => strcmp(mb_strtolower($a), mb_strtolower($b)));
    }
}
