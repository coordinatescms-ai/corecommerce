<?php

namespace App\PriceBulk;

use App\Support\Money;

/**
 * The arithmetic of a bulk price change, in cents (integers: no floating point errors).
 *
 *  - promo (a sale) + decrease: the current price becomes the old (crossed-out) price, the reduced price becomes the price
 *    (when the price cannot be lowered the product is left as it is);
 *  - promo + increase: the raised price becomes the price, the old price is cleared (the sale is over);
 *  - no promo: the percentage / amount is added to (subtracted from) both prices; an old price that is not set stays empty.
 * Results are rounded (half up) to cents or to whole units; a price that would be zero or negative becomes the minimum price.
 */
final class PriceCalculator
{
    /** What a price that would drop to zero or below becomes: 1.00 of the shop currency. */
    public const MIN_PRICE = 100;

    /**
     * @return array{0: int, 1: ?int} the new price and the new old price (cents)
     */
    public static function calculate(PriceChange $change, int $price, ?int $oldPrice): array
    {
        $new = self::adjust($change, $price);

        if ($change->promo) {
            if ($change->direction === 'increase') {
                return [$new, null];
            }

            // A sale that does not lower the price (the minimum price is reached, the discount rounds to nothing) changes nothing:
            // the current price must not replace a real old price.
            return $new < $price ? [$new, $price] : [$price, $oldPrice];
        }

        return [$new, $oldPrice !== null ? self::adjust($change, $oldPrice) : null];
    }

    /** One amount moved by the percentage / the sum, rounded and kept inside the allowed range. */
    public static function adjust(PriceChange $change, int $cents): int
    {
        $sign = $change->direction === 'decrease' ? -1 : 1;

        if ($change->unit === 'percent') {
            // value = hundredths of a percent: 12.5 % = 1250; cents * (10000 +- 1250) / 10000, half up.
            $result = intdiv($cents * (10000 + $sign * $change->value) + 5000, 10000);
        } else {
            $result = $cents + $sign * $change->value;
        }

        if ($change->rounding === 'integer') {
            $result = intdiv($result + 50, 100) * 100;
        }

        if ($result <= 0) {
            return self::MIN_PRICE;
        }

        return min($result, Money::MAX_CENTS);
    }
}
