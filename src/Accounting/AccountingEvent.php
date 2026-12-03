<?php

declare(strict_types=1);

namespace App\Accounting;

/** Something that matters to bookkeeping happened. */
final class AccountingEvent
{
    public const ORDER_PLACED = 'order_placed';
    public const ORDER_STATUS_CHANGED = 'order_status_changed';
    public const REFUND = 'refund';

    /**
     * @param string $type one of the constants above
     * @param array<string, mixed> $data order_placed: []; order_status_changed: from, to; refund: payment_id, amount, currency, source
     */
    public function __construct(
        public readonly string $type,
        public readonly int $orderId,
        public readonly array $data = []
    ) {
    }

    /** @return array{type: string, order_id: int, data: array<string, mixed>} */
    public function toArray(): array
    {
        return ['type' => $this->type, 'order_id' => $this->orderId, 'data' => $this->data];
    }

    /** @param array<mixed> $payload */
    public static function fromArray(array $payload): self
    {
        return new self((string) ($payload['type'] ?? ''), (int) ($payload['order_id'] ?? 0), is_array($payload['data'] ?? null) ? $payload['data'] : []);
    }
}
