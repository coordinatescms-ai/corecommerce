<?php

namespace App\Services;

use App\Tax\PostcodeAwareTaxProvider;
use App\Tax\RegionAwareTaxProvider;
use App\Tax\ShippingTaxProvider;
use App\Tax\TaxProviderRegistry;

/** Global tax settings: are taxes charged, do the prices contain the tax, and who calculates it. */
class TaxSettingsService
{
    public const PREFIX = 'tax.';

    public function __construct(private SettingsService $settings, private ?TaxProviderRegistry $providers = null)
    {
    }

    /** Taxes are charged at all (default: no — nothing changes until the owner turns it on). */
    public function enabled(): bool
    {
        return $this->settings->get(self::PREFIX . 'enabled', '0') === '1';
    }

    /** The prices of the shop contain the tax (EU, UK, Ukraine); false = the tax is added at checkout (USA, Canada). */
    public function pricesIncludeTax(): bool
    {
        return $this->settings->get(self::PREFIX . 'prices_include', '0') === '1';
    }

    /** Code of the chosen provider; "manual" when the chosen one is not installed any more. */
    public function providerCode(): string
    {
        $code = (string) $this->settings->get(self::PREFIX . 'provider', TaxProviderRegistry::MANUAL);

        return $this->providers === null || $this->providers->has($code) ? $code : TaxProviderRegistry::MANUAL;
    }

    /** The chosen provider wants the state / province of this country (see RegionAwareTaxProvider). */
    public function providerNeedsRegion(string $country): bool
    {
        $provider = $this->providers?->get($this->providerCode());

        return $provider instanceof RegionAwareTaxProvider && in_array($country, $provider->regionCountries(), true);
    }

    /** The chosen provider wants the postal code of this country (see PostcodeAwareTaxProvider). */
    public function providerNeedsPostcode(string $country): bool
    {
        $provider = $this->providers?->get($this->providerCode());

        return $provider instanceof PostcodeAwareTaxProvider && in_array($country, $provider->postcodeCountries(), true);
    }

    /** The chosen provider also taxes the delivery (see ShippingTaxProvider); false when taxes are off. */
    public function providerTaxesShipping(): bool
    {
        return $this->enabled() && $this->providers?->get($this->providerCode()) instanceof ShippingTaxProvider;
    }

    /** @return array{enabled: bool, prices_include: bool, provider: string} */
    public function formValues(): array
    {
        return ['enabled' => $this->enabled(), 'prices_include' => $this->pricesIncludeTax(), 'provider' => $this->providerCode()];
    }

    /**
     * @param array $input raw $_POST
     * @return array{saved: bool, errors: array<string,string>, values: array}
     */
    public function save(array $input): array
    {
        $provider = is_string($input['provider'] ?? null) ? trim($input['provider']) : TaxProviderRegistry::MANUAL;
        $values = ['enabled' => !empty($input['enabled']), 'prices_include' => !empty($input['prices_include']), 'provider' => $provider];
        $errors = [];

        if ($this->providers !== null && !$this->providers->has($provider)) {
            $errors['provider'] = 'error_tax_provider_invalid';
        }

        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'values' => $values];
        }

        $this->settings->setMany([
            self::PREFIX . 'enabled' => $values['enabled'] ? '1' : '0',
            self::PREFIX . 'prices_include' => $values['prices_include'] ? '1' : '0',
            self::PREFIX . 'provider' => $provider,
        ]);

        return ['saved' => true, 'errors' => [], 'values' => $values];
    }
}
