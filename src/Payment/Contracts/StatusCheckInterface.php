<?php

namespace App\Payment\Contracts;

use App\Payment\Dto\PaymentNotification;
use App\Payment\Exceptions\PaymentGatewayException;

/** Optional: a gateway that can be asked where a payment is (a lost webhook is then not a lost payment). */
interface StatusCheckInterface
{
    /**
     * @param ?string $externalId the id the gateway reported for the payment (PaymentAction / PaymentNotification), when known
     * @return ?PaymentNotification the same report as a webhook would give; null when the gateway does not know the payment
     * @throws PaymentGatewayException the gateway is unreachable
     */
    public function fetchStatus(string $reference, ?string $externalId = null): ?PaymentNotification;
}
