<?php

namespace App\Delivery\Dto;

final class ShipmentRequest
{
    /**
     * @param string $reference  stable id of this shipment (the carrier must not create a second waybill for it)
     * @param array  $recipient  ['name' => ..., 'phone' => ..., 'email' => ...] (email may be empty)
     * @param string $currency   ISO code of the order currency ('' = unknown): declaredCents and the items' prices are in it
     * @param ParcelItem[] $items the goods with their customs data (empty = unknown)
     */
    public function __construct(
        public readonly string $reference,
        public readonly int $orderId,
        public readonly string $country,
        public readonly array $destination,
        public readonly array $recipient,
        public readonly int $weightGrams,
        public readonly int $declaredCents,
        public readonly string $description,
        public readonly string $currency = '',
        public readonly array $items = []
    ) {
    }
}
