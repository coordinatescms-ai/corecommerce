<?php

namespace App\Delivery\Dto;

final class QuoteRequest
{
    /**
     * @param string $country        ISO code
     * @param array  $destination    normalised destination (see CarrierInterface::normalizeDestination)
     * @param int    $declaredCents  value of the goods, in the shop currency's cents
     * @param int    $weightGrams    0 = unknown
     * @param int    $methodPriceCents the flat price configured on the delivery method (carriers without an API use it)
     * @param ParcelItem[] $items    the goods (weight, size, customs data); empty when the caller does not know them
     */
    public function __construct(
        public readonly string $country,
        public readonly array $destination,
        public readonly int $declaredCents,
        public readonly int $weightGrams,
        public readonly string $currency,
        public readonly int $methodPriceCents = 0,
        public readonly array $items = []
    ) {
    }
}
