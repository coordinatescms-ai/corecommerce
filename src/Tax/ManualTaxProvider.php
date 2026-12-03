<?php

namespace App\Tax;

use App\Services\TaxClassService;
use App\Services\TaxRateService;

/** The built-in provider: rates typed in the admin (Checkout → Taxes). Class of a product + zone of the address = rate. */
class ManualTaxProvider implements TaxProviderInterface
{
    public function __construct(private TaxRateService $rates, private TaxClassService $classes)
    {
    }

    public function code(): string
    {
        return TaxProviderRegistry::MANUAL;
    }

    public function labelKey(): string
    {
        return 'tax_provider_manual';
    }

    public function calculateTax(TaxAddress $address, array $items, bool $pricesIncludeTax): TaxResult
    {
        if ($address->country === null || $address->country === '' || $items === []) {
            return new TaxResult();
        }

        $rates = $this->rates->ratesFor($address->country, $address->region);

        if ($rates === []) {
            return new TaxResult();
        }

        $classOf = $this->classes->classIdsForProducts(array_map(fn (TaxItem $i): int => $i->productId, $items));
        $groups = [];

        foreach ($items as $item) {
            $rate = $rates[$classOf[$item->productId] ?? 0] ?? null;

            if ($rate === null || $rate['rate_bp'] <= 0 || $item->amountCents <= 0) {
                continue;
            }

            $key = $rate['name'] . "\0" . $rate['rate_bp'];
            $groups[$key] = ['name' => $rate['name'], 'rate_bp' => $rate['rate_bp'], 'base' => ($groups[$key]['base'] ?? 0) + $item->amountCents];
        }

        $lines = [];

        foreach ($groups as $group) {
            $bp = $group['rate_bp'];
            $base = $group['base'];
            // Prices with the tax: the tax is the part of the amount (amount - amount / (1 + rate)); otherwise it is rate x amount.
            $cents = $pricesIncludeTax ? $base - self::divide($base * 10000, 10000 + $bp) : self::divide($base * $bp, 10000);

            if ($cents > 0) {
                $lines[] = ['name' => $group['name'], 'rate_bp' => $bp, 'cents' => $cents, 'included' => $pricesIncludeTax];
            }
        }

        return new TaxResult($lines);
    }

    /** Integer division rounded half up. */
    private static function divide(int $value, int $by): int
    {
        return intdiv($value * 2 + $by, $by * 2);
    }
}
