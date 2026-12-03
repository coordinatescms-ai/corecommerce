<?php

declare(strict_types=1);

namespace App\Payment;

use CoreCommerce\Core\Application;
use CoreCommerce\Core\Hooks\HookService;

/**
 * What happened to the money of an order, told to whoever listens (accounting plugins). Raised inside the transaction that saved it;
 * a listener that fails is logged and the payment goes on (see OrderEvents).
 *
 *   payment.refunded  (array $refund)   money went back to the buyer. Keys: order_id, payment_id, amount ("12.50": this refund only), currency, source (admin | gateway)
 */
final class PaymentEvents
{
    public const REFUNDED = 'payment.refunded';

    /** @param array<string, mixed> $refund */
    public static function refunded(array $refund): void
    {
        try {
            Application::getInstance()->make(HookService::class)->do(self::REFUNDED, $refund);
        } catch (\Throwable $e) {
            \App\Logging\Logger::default()->error('Listener of ' . self::REFUNDED . ' failed', ['exception' => $e]);
        }
    }
}
