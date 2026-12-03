<?php

namespace App\Services;

use App\Delivery\IsoCountries;
use App\Support\CountryNames;
use App\Tax\RegionCatalog;

/**
 * Countries for drop-down lists: the ones allowed on the Delivery tab (nothing set there = every country).
 * Codes that are already used somewhere (a rule, a tax rate) stay in the list, so editing does not silently drop them.
 */
class CountryOptionsService
{
    public function __construct(private DeliverySettingsService $delivery)
    {
    }

    /** @return string[] */
    public function allowed(): array
    {
        $codes = $this->delivery->countries();

        return $codes === [] ? IsoCountries::CODES : $codes;
    }

    /**
     * @param string[] $keep codes to include even when delivery does not allow them
     * @return array<int,array{value:string,label:string}> sorted by name
     */
    public function options(string $locale, array $keep = []): array
    {
        return $this->labelled(array_values(array_unique(array_merge($this->allowed(), array_filter($keep, fn ($c): bool => is_string($c) && IsoCountries::isValid($c))))), $locale);
    }

    /**
     * @param string[] $codes
     * @return array<int,array{value:string,label:string}> sorted by name
     */
    private function labelled(array $codes, string $locale): array
    {
        $options = array_map(fn (string $code): array => ['value' => $code, 'label' => CountryNames::name($code, $locale) . ' (' . $code . ')'], $codes);
        usort($options, fn (array $a, array $b): int => strcoll(mb_strtolower($a['label']), mb_strtolower($b['label'])));

        return $options;
    }

    /**
     * Countries for the "country of the regions" drop-down: allowed ones that have regions in the ISO 3166-2 catalog.
     *
     * @param string[] $keep region values ("US-CA") whose countries must stay in the list
     * @return array<int,array{value:string,label:string}>
     */
    public function regionCountryOptions(string $locale, array $keep = []): array
    {
        $codes = array_values(array_filter($this->allowed(), fn (string $c): bool => RegionCatalog::hasRegions($c)));

        foreach ($keep as $value) {
            if (is_string($value) && RegionCatalog::isQualified($value)) {
                $codes[] = substr($value, 0, 2);
            }
        }

        return $this->labelled(array_values(array_unique($codes)), $locale);
    }

    /**
     * The regions of the countries that the given region values belong to, grouped by country (values "US-CA"). It is the initial content of a
     * region list: later the page asks /geo/regions/{country} whenever the country changes, so only the chosen country's regions are ever shown.
     *
     * @param string[] $values region values ("US-CA")
     * @return array<int,array{country:string,label:string,options:array<int,array{value:string,label:string}>}>
     */
    public function regionGroups(string $locale, array $values = []): array
    {
        $countries = [];

        foreach ($values as $value) {
            if (is_string($value) && RegionCatalog::isQualified($value)) {
                $countries[substr($value, 0, 2)] = true;
            }
        }

        $groups = [];

        foreach (array_keys($countries) as $country) {
            $groups[] = ['country' => $country, 'label' => $this->label($country, $locale), 'options' => $this->regionOptions($country, $locale)];
        }

        return $groups;
    }

    /** @return array<int,array{value:string,label:string}> the regions of one country, values "US-CA"; [] = the country has none */
    public function regionOptions(string $country, string $locale): array
    {
        $options = [];

        foreach (RegionCatalog::regions($country, $locale) as $code => $name) {
            $options[] = ['value' => $country . '-' . $code, 'label' => $name];
        }

        return $options;
    }

    /** "US-CA" -> "California (US)" for lists and summaries. */
    public function regionLabel(string $value, string $locale): string
    {
        [$country, $code] = array_pad(explode('-', $value, 2), 2, '');

        return RegionCatalog::name($country, $code, $locale) . ' (' . $country . ')';
    }

    public function label(string $code, string $locale): string
    {
        return CountryNames::name($code, $locale) . ' (' . $code . ')';
    }
}
