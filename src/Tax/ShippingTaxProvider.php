<?php

namespace App\Tax;

/**
 * Optional for a TaxProviderInterface: the provider can also tax the delivery (in some countries and states it is taxed).
 * TaxService then calls it instead of calculateTax() once the cost of the delivery is known; the delivery is NOT one of $items.
 */
interface ShippingTaxProvider
{
    /** @param TaxItem[] $items the same lines as in calculateTax() (amounts after discounts) @param int $shippingCents what the buyer pays for the delivery (0 = free) */
    public function calculateTaxWithShipping(TaxAddress $address, array $items, int $shippingCents, bool $pricesIncludeTax): TaxResult;
}
