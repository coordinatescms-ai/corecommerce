<?php

namespace App\Checkout;

/**
 * What the rules of checkout are asked about. Amounts are in cents of the shop currency.
 * country / region / delivery / payment are null until the buyer has chosen them: a condition about something not chosen yet never matches.
 */
/** region = country and state / province as "US-CA". */
final class RuleContext
{
    public function __construct(
        public readonly int $subtotalCents,
        public readonly int $quantity,
        public readonly ?string $country = null,
        public readonly bool $loggedIn = false,
        public readonly ?int $deliveryMethodId = null,
        public readonly ?int $paymentMethodId = null,
        public readonly ?string $region = null,
    ) {
    }
}
