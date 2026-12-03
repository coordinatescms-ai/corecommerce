<?php

declare(strict_types=1);

namespace App\Accounting;

/**
 * A neutral copy of an order for bookkeeping. Amounts are strings with 2 decimals, exactly as stored (no float arithmetic).
 * The country-specific parts (numbering, VAT breakdown, fiscal codes) are added by the provider, not by the core.
 */
final class AccountingDocument
{
    public const INVOICE = 'invoice';
    public const CREDIT_NOTE = 'credit_note';

    /**
     * @param array<string, string> $customer name, email, phone, country, region, postcode, address
     * @param list<array{sku: string, name: string, quantity: int, unit_price: string, line_total: string}> $lines
     * @param list<array<string, mixed>> $adjustments discounts, fees and taxes of checkout, as saved with the order
     */
    public function __construct(
        public readonly string $type,
        public readonly int $orderId,
        public readonly string $currency,
        public readonly string $createdAt,
        public readonly string $locale,
        public readonly array $customer,
        public readonly array $lines,
        public readonly array $adjustments,
        public readonly string $subtotal,
        public readonly string $deliveryName,
        public readonly string $deliveryCost,
        public readonly string $total,
        public readonly bool $pricesIncludeTax,
        public readonly string $paymentMethod
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
