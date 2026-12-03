<?php

namespace App\Delivery\Dto;

/** What the core asks a carrier about: one waybill. The phone is there for carriers that want it to show the status. */
final class TrackingQuery
{
    public function __construct(
        public readonly string $trackingNumber,
        public readonly string $recipientPhone = '',
        public readonly string $reference = ''
    ) {
    }
}
