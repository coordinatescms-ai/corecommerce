<?php

namespace App\Delivery\Contracts;

/** Read access of a carrier to the settings the administrator saved for it. */
interface CarrierSettingsInterface
{
    public function get(string $carrierCode, string $key, ?string $default = null): ?string;
}
