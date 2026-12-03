<?php

namespace App\Delivery;

use App\Delivery\Contracts\CarrierSettingsInterface;
use App\Services\SettingsService;

/** Carrier settings live in the shared settings table: delivery.carrier.<code>.<key>. */
class CarrierSettings implements CarrierSettingsInterface
{
    public const PREFIX = 'delivery.carrier.';

    public function __construct(private SettingsService $settings)
    {
    }

    public function get(string $carrierCode, string $key, ?string $default = null): ?string
    {
        return $this->settings->get(self::PREFIX . $carrierCode . '.' . $key, $default);
    }
}
