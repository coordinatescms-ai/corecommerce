<?php

namespace App\Delivery\Contracts;

/**
 * Optional for a carrier whose destination rules depend on the country (a postal code is required in one country and
 * does not exist in another). When a carrier implements it, ShipmentService calls this instead of normalizeDestination().
 */
interface CountryAwareCarrierInterface
{
    /**
     * @param string $country ISO code of the destination
     * @return array{data: array<string,string>, errors: array<string,string>} the same shape as CarrierInterface::normalizeDestination()
     */
    public function normalizeDestinationFor(string $country, array $input): array;
}
