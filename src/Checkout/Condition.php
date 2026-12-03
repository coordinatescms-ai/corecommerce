<?php

namespace App\Checkout;

/** One condition of a rule: "<field> <op> <value>". The value is already clean (cents, int, list of ISO codes, 'guest'|'user', method id). */
final class Condition
{
    public const SUBTOTAL = 'subtotal';
    public const QUANTITY = 'quantity';
    public const COUNTRY = 'country';
    public const CUSTOMER = 'customer';
    public const DELIVERY = 'delivery_method';
    public const PAYMENT = 'payment_method';
    public const REGION = 'region';

    public const NUMBER_OPS = ['gte', 'gt', 'lte', 'lt', 'eq'];
    public const LIST_OPS = ['in', 'not_in'];
    public const IS_OPS = ['is', 'is_not'];

    /** field => allowed operators */
    public const FIELDS = [
        self::SUBTOTAL => self::NUMBER_OPS,
        self::QUANTITY => self::NUMBER_OPS,
        self::COUNTRY => self::LIST_OPS,
        self::REGION => self::LIST_OPS,
        self::CUSTOMER => ['is'],
        self::DELIVERY => self::IS_OPS,
        self::PAYMENT => self::IS_OPS,
    ];

    public function __construct(
        public readonly string $field,
        public readonly string $op,
        public readonly mixed $value,
    ) {
    }

    public function isValid(): bool
    {
        return in_array($this->op, self::FIELDS[$this->field] ?? [], true);
    }

    public function matches(RuleContext $context): bool
    {
        if (!$this->isValid()) {
            return false;
        }

        return match ($this->field) {
            self::SUBTOTAL => $this->compare($context->subtotalCents),
            self::QUANTITY => $this->compare($context->quantity),
            self::COUNTRY => $context->country !== null
                && (in_array($context->country, (array) $this->value, true) === ($this->op === 'in')),
            self::REGION => $context->region !== null
                && (in_array($context->region, (array) $this->value, true) === ($this->op === 'in')),
            self::CUSTOMER => $this->value === ($context->loggedIn ? 'user' : 'guest'),
            self::DELIVERY => $this->sameId($context->deliveryMethodId),
            self::PAYMENT => $this->sameId($context->paymentMethodId),
            default => false,
        };
    }

    private function compare(int $actual): bool
    {
        $expected = (int) $this->value;

        return match ($this->op) {
            'gte' => $actual >= $expected,
            'gt' => $actual > $expected,
            'lte' => $actual <= $expected,
            'lt' => $actual < $expected,
            'eq' => $actual === $expected,
            default => false,
        };
    }

    private function sameId(?int $chosen): bool
    {
        return $chosen !== null && (($chosen === (int) $this->value) === ($this->op === 'is'));
    }
}
