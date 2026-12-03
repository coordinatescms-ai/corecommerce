<?php

namespace App\Tax;

/** Optional for a TaxProviderInterface: in these countries the tax depends on the postal code (the USA: it differs from city to city), so checkout asks for it. */
interface PostcodeAwareTaxProvider
{
    /** @return string[] ISO codes of the countries */
    public function postcodeCountries(): array;
}
