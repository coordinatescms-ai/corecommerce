<?php

namespace App\Payment;

use App\Payment\Dto\PaymentAction;
use App\Payment\Dto\PaymentNotification;
use App\Payment\Dto\PaymentRequest;
use App\Payment\Exceptions\InvalidNotificationException;
use App\Payment\Exceptions\PaymentGatewayException;

/** Built-in "gateway" without online payment: cash on delivery, bank transfer, payment at the pickup point. */
class OfflineGateway implements PaymentGatewayInterface
{
    public function code(): string
    {
        return 'offline';
    }

    public function labelKey(): string
    {
        return 'payment_gateway_offline';
    }

    public function isOnline(): bool
    {
        return false;
    }

    public function settingsFields(): array
    {
        return [];
    }

    public function isAvailable(string $currency): bool
    {
        return true;
    }

    public function formOrigins(): array
    {
        return [];
    }

    public function initiate(PaymentRequest $request): PaymentAction
    {
        throw new PaymentGatewayException('The offline gateway has nothing to pay online.');
    }

    public function parseNotification(string $rawBody, array $post, array $headers): PaymentNotification
    {
        throw new InvalidNotificationException('The offline gateway receives no notifications.');
    }
}
