<?php

namespace App\Tax;

/**
 * Optional for a TaxProviderInterface: the provider needs the state / province of the buyer in these countries
 * (the USA, Canada: the tax depends on it), so checkout asks for it even when no regional rate is typed in the admin.
 */
interface RegionAwareTaxProvider
{
    /** @return string[] ISO codes of the countries (only those that have regions in RegionCatalog matter) */
    public function regionCountries(): array;
}
