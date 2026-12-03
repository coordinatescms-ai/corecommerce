<?php

namespace App\Payment\Dto;

/** The shared language of payment statuses: a gateway translates its own into these. */
final class PaymentStatus
{
    public const PENDING = 'pending';
    public const PAID = 'paid';
    public const FAILED = 'failed';
    public const REFUNDED = 'refunded';

    public const ALL = [self::PENDING, self::PAID, self::FAILED, self::REFUNDED];
}
