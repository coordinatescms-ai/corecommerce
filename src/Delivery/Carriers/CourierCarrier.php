<?php

namespace App\Delivery\Carriers;

use App\Delivery\Contracts\CarrierInterface;
use App\Delivery\Contracts\DestinationField;
use App\Delivery\DestinationNormalizer;
use App\Delivery\Dto\Quote;
use App\Delivery\Dto\QuoteRequest;
use App\Delivery\Dto\ShipmentRequest;
use App\Delivery\Dto\ShipmentResult;
use App\Delivery\Exceptions\PermanentCarrierException;

/** Built-in: the shop's own courier, "address to the door" at the flat price of the delivery method. */
class CourierCarrier implements CarrierInterface
{
    public function code(): string
    {
        return 'courier';
    }

    public function labelKey(): string
    {
        return 'delivery_carrier_courier';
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
        return [
            new DestinationField('city', 'delivery_dest_city', 'text', true, null, null, 100),
            new DestinationField('address', 'delivery_dest_address', 'text', true, null, null, 255),
            new DestinationField('postal_code', 'delivery_dest_postal_code', 'text', false, null, null, 20),
        ];
    }

    public function normalizeDestination(array $input): array
    {
        return DestinationNormalizer::normalize($this->destinationFields(), $input);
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
        throw new PermanentCarrierException('The courier has no waybills.');
    }
}
