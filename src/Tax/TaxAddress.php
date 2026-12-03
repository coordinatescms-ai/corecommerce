<?php

namespace App\Tax;

/** Where the order goes: the tax depends on it. Country = ISO code, region = the code of a state / province (as in RegionCatalog). Either can be unknown; the postal code is only known when checkout asked for it (PostcodeAwareTaxProvider). */
final class TaxAddress
{
    public function __construct(
        public readonly ?string $country = null,
        public readonly ?string $region = null,
        public readonly ?string $postcode = null,
    ) {
    }
}
