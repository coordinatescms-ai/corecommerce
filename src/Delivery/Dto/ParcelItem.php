<?php

namespace App\Delivery\Dto;

/**
 * One kind of goods inside a parcel: what an international carrier needs for the customs declaration (commercial invoice)
 * and for pricing (weight, size). The customs fields are NULL when the shop owner did not fill them in on the product.
 */
final class ParcelItem
{
    /**
     * @param int         $unitPriceCents price of ONE piece, in the cents of the order currency
     * @param int         $weightGrams    of ONE piece, 0 = unknown
     * @param string|null $hsCode         digits only (6 to 12)
     * @param string|null $originCountry  ISO 3166-1 alpha-2
     */
    public function __construct(
        public readonly string $sku,
        public readonly string $name,
        public readonly int $quantity,
        public readonly int $unitPriceCents,
        public readonly int $weightGrams = 0,
        public readonly ?float $lengthCm = null,
        public readonly ?float $widthCm = null,
        public readonly ?float $heightCm = null,
        public readonly ?string $hsCode = null,
        public readonly ?string $originCountry = null,
        public readonly ?string $customsDescription = null
    ) {
    }

    /** Short stable description of what changes a PRICE (used in cache keys): not names, not customs data. */
    public function pricingKey(): array
    {
        return [$this->quantity, $this->unitPriceCents, $this->weightGrams, $this->lengthCm, $this->widthCm, $this->heightCm];
    }
}
