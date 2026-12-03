<?php

namespace App\Payment\Dto;

/** What the core tells a gateway about one payment attempt. $reference is unique per attempt (a retry gets a new one). */
final class PaymentRequest
{
    public function __construct(
        public readonly int $orderId,
        public readonly string $reference,
        public readonly int $amountCents,
        public readonly string $currency,
        public readonly string $description,
        public readonly string $email,
        public readonly string $locale,
        public readonly string $returnUrl,
        public readonly string $callbackUrl
    ) {
    }
}
