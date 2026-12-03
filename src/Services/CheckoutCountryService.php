<?php

namespace App\Services;

use App\Support\CdnCountry;

/**
 * Which country an order goes to when the buyer is not asked.
 * Delivery settings → "Activate for sale / delivery" on: checkout shows the country (and region) choice.
 * Off: the country is set by the shop — the default country of the Delivery tab; without it the visitor's country from the CDN header (when it is a country
 * the shop delivers to; see CdnCountry); without that, the only allowed country. When none of these gives an answer the choice is shown after all, so nobody is stuck.
 */
class CheckoutCountryService
{
    public function __construct(private DeliverySettingsService $delivery, private CdnCountry $cdn)
    {
    }

    /** The country the shop sets for the order; null = unknown. */
    public function resolve(): ?string
    {
        $default = $this->delivery->defaultCountry();

        if ($default !== null && $this->delivery->isCountryAllowed($default)) {
            return $default;
        }

        $visitor = $this->cdn->country();

        if ($visitor !== null && $this->delivery->isCountryAllowed($visitor)) {
            return $visitor;
        }

        $allowed = $this->delivery->countries();

        return count($allowed) === 1 ? $allowed[0] : null;
    }

    /** Does checkout let the buyer choose the country and the region? */
    public function choiceVisible(): bool
    {
        return $this->delivery->countryChoice() || $this->resolve() === null;
    }
}
