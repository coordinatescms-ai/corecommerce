<?php

namespace App\Tax;

/**
 * A way to find the tax of an order. The core ships ManualTaxProvider (rates the owner types in the admin);
 * a plugin can add another one (TaxJar, Stripe Tax, a national service…) by implementing this interface and registering it
 * in TaxProviderRegistry — the core does not change.
 */
interface TaxProviderInterface
{
    /** Stable code kept in the settings ("manual", "taxjar"). */
    public function code(): string;

    /** Translation key of the name shown in the settings. */
    public function labelKey(): string;

    /**
     * @param TaxItem[] $items the lines of the cart; the amount of each is already net of discounts
     * @param bool $pricesIncludeTax true: the amounts contain the tax (return it as included lines); false: the tax is on top of them
     * @return TaxResult must not throw for an unknown address: return no lines
     */
    public function calculateTax(TaxAddress $address, array $items, bool $pricesIncludeTax): TaxResult;
}
