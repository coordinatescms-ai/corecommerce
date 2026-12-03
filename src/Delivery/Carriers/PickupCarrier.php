<?php

namespace App\Delivery\Carriers;

use App\Delivery\Contracts\CarrierInterface;
use App\Delivery\Dto\Quote;
use App\Delivery\Dto\QuoteRequest;
use App\Delivery\Dto\ShipmentRequest;
use App\Delivery\Dto\ShipmentResult;
use App\Delivery\Exceptions\PermanentCarrierException;

/** Built-in: the buyer collects the order at the shop / warehouse (address is set on the delivery method). */
class PickupCarrier implements CarrierInterface
{
    public function code(): string
    {
        return 'pickup';
    }

    public function labelKey(): string
    {
        return 'delivery_carrier_pickup';
    }

    public function countries(): array
    {
        return [];
    }

    public function settingsFields(): array
    {
        return [];
    }

    public function destinationFields(): array
    {
        return [];
    }

    public function normalizeDestination(array $input): array
    {
        return ['data' => [], 'errors' => []];
    }

    public function quote(QuoteRequest $request): Quote
    {
        return new Quote($request->methodPriceCents, $request->currency);
    }

    public function createsShipments(): bool
    {
        return false;
    }

    public function createShipment(ShipmentRequest $request): ShipmentResult
    {
        throw new PermanentCarrierException('Pickup has no waybills.');
    }
}
