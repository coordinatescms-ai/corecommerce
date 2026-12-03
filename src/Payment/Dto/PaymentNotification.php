<?php

namespace App\Payment\Dto;

/**
 * What a gateway reports about a payment. The amount and the currency are what the gateway really took: the core compares them with the order.
 * For "refunded" the amount is the TOTAL given back so far (less than the payment = a partial refund): a repeated or late report cannot count twice.
 */
final class PaymentNotification
{
    public function __construct(
        public readonly string $reference,
        public readonly string $status,
        public readonly int $amountCents,
        public readonly string $currency,
        public readonly ?string $externalId = null,
        public readonly ?string $message = null
    ) {
        if (!in_array($status, PaymentStatus::ALL, true)) {
            throw new \InvalidArgumentException('Unknown payment status.');
        }
    }
}
