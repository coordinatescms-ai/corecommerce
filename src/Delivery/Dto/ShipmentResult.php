<?php

namespace App\Delivery\Dto;

final class ShipmentResult
{
    public function __construct(public readonly string $trackingNumber, public readonly ?string $labelUrl = null)
    {
    }
}
