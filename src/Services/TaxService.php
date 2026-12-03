<?php

namespace App\Services;

use App\Tax\TaxAddress;
use App\Tax\TaxItem;
use App\Tax\ShippingTaxProvider;
use App\Tax\TaxProviderRegistry;
use App\Tax\TaxResult;

/** The tax of an order: applies the global settings and the chosen provider. */
class TaxService
{
    public function __construct(private TaxSettingsService $settings, private TaxProviderRegistry $providers)
    {
    }

    /**
     * @param TaxItem[] $items lines of the cart with the amount BEFORE discounts
     * @param int $discountCents all discounts of the order: they are shared between the lines in proportion to the amounts
     * @param int $shippingCents the delivery the buyer pays (0 = not known yet / free); taxed only by a provider that can (ShippingTaxProvider)
     */
    public function calculate(TaxAddress $address, array $items, int $discountCents = 0, int $shippingCents = 0): TaxResult
    {
        if (!$this->settings->enabled() || $items === []) {
            return new TaxResult();
        }

        $provider = $this->providers->get($this->settings->providerCode()) ?? $this->providers->get(TaxProviderRegistry::MANUAL);

        if ($provider === null) {
            return new TaxResult();
        }

        $shares = self::share(array_map(fn (TaxItem $i): int => $i->amountCents, $items), $discountCents);
        $net = [];

        foreach ($items as $index => $item) {
            $net[] = new TaxItem($item->productId, $item->amountCents - $shares[$index], $item->quantity);
        }

        try {
            if ($shippingCents > 0 && $provider instanceof ShippingTaxProvider) {
                return $provider->calculateTaxWithShipping($address, $net, $shippingCents, $this->settings->pricesIncludeTax());
            }

            return $provider->calculateTax($address, $net, $this->settings->pricesIncludeTax());
        } catch (\Throwable $e) {
            // A tax service that is down must not stop the shop: no tax is better than no checkout, and the owner finds it in the log.
            error_log('Tax provider "' . $provider->code() . '" failed: ' . $e->getMessage());

            return new TaxResult();
        }
    }

    /**
     * Splits $total in proportion to $amounts; the shares add up exactly to $total (the largest remainders get the spare cents)
     * and never exceed their amount.
     *
     * @param int[] $amounts
     * @return int[]
     */
    public static function share(array $amounts, int $total): array
    {
        $sum = array_sum($amounts);
        $total = max(0, min($total, $sum));
        $shares = array_fill(0, count($amounts), 0);

        if ($sum <= 0 || $total <= 0) {
            return $shares;
        }

        $remainders = [];

        foreach ($amounts as $i => $amount) {
            $exact = $amount * $total;
            $shares[$i] = intdiv($exact, $sum);
            $remainders[$i] = $exact % $sum;
        }

        $left = $total - array_sum($shares);
        arsort($remainders);

        foreach (array_keys($remainders) as $i) {
            if ($left <= 0) {
                break;
            }

            if ($shares[$i] < $amounts[$i]) {
                $shares[$i]++;
                $left--;
            }
        }

        return $shares;
    }
}
