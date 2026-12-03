<?php

namespace App\Payment\Contracts;

use App\Payment\Exceptions\PaymentGatewayException;

/** Optional: a gateway that can return money to the buyer. */
interface RefundableInterface
{
    /**
     * Returns the whole amount of a paid payment.
     *
     * @param string $reference  the reference the core gave in PaymentRequest
     * @param ?string $externalId the id the gateway reported for the payment (PaymentAction / PaymentNotification), when known
     * @param ?string $requestId  unique for each refund request (a payment may be refunded in parts): a gateway may use it as the idempotency key of the call
     * @throws PaymentGatewayException the gateway refused or is unreachable (the message is for the log)
     */
    public function refund(string $reference, int $amountCents, string $currency, ?string $externalId = null, ?string $requestId = null): void;
}
