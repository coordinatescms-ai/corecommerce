<?php

namespace App\Delivery\Dto;

final class Quote
{
    /** @param bool $estimated true when the price is the method's flat fallback because the carrier did not answer */
    public function __construct(
        public readonly int $amountCents,
        public readonly string $currency,
        public readonly ?int $etaDays = null,
        public readonly bool $estimated = false
    ) {
        if ($amountCents < 0) {
            throw new \InvalidArgumentException('A delivery price cannot be negative.');
        }
    }

    public function toArray(): array
    {
        return ['amount' => $this->amountCents, 'currency' => $this->currency, 'eta' => $this->etaDays, 'estimated' => $this->estimated];
    }

    public static function fromArray(array $data): self
    {
        return new self((int) $data['amount'], (string) $data['currency'], isset($data['eta']) ? (int) $data['eta'] : null, (bool) ($data['estimated'] ?? false));
    }

    public function asEstimated(): self
    {
        return new self($this->amountCents, $this->currency, $this->etaDays, true);
    }
}
