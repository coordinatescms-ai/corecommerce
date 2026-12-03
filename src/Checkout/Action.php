<?php

namespace App\Checkout;

/**
 * What a matching rule does. $value: cents (min_order, *_fixed), basis points (*_percent; 1050 = 10.50 %),
 * a method id (hide_delivery, hide_payment), null (free_delivery).
 */
final class Action
{
    public const MIN_ORDER = 'min_order';
    public const DISCOUNT_PERCENT = 'discount_percent';
    public const DISCOUNT_FIXED = 'discount_fixed';
    public const FEE_PERCENT = 'fee_percent';
    public const FEE_FIXED = 'fee_fixed';
    public const FREE_DELIVERY = 'free_delivery';
    public const HIDE_DELIVERY = 'hide_delivery';
    public const HIDE_PAYMENT = 'hide_payment';

    /** type => kind of its value: money | percent | method | none */
    public const TYPES = [
        self::MIN_ORDER => 'money',
        self::DISCOUNT_PERCENT => 'percent',
        self::DISCOUNT_FIXED => 'money',
        self::FEE_PERCENT => 'percent',
        self::FEE_FIXED => 'money',
        self::FREE_DELIVERY => 'none',
        self::HIDE_DELIVERY => 'method',
        self::HIDE_PAYMENT => 'method',
    ];

    public function __construct(
        public readonly string $type,
        public readonly int|null $value = null,
    ) {
    }

    public function isValid(): bool
    {
        $kind = self::TYPES[$this->type] ?? null;

        return match ($kind) {
            'money', 'method' => $this->value !== null && $this->value > 0,
            'percent' => $this->value !== null && $this->value > 0 && $this->value <= 10000,
            'none' => true,
            default => false,
        };
    }
}
