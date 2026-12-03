<?php

namespace App\Tax;

/** The tax providers that are available (the built-in manual one and those added by plugins). */
class TaxProviderRegistry
{
    public const MANUAL = 'manual';

    /** @var array<string,TaxProviderInterface> */
    private array $providers = [];

    public function register(TaxProviderInterface $provider): void
    {
        if (isset($this->providers[$provider->code()])) {
            throw new \LogicException('Tax provider "' . $provider->code() . '" is already registered.');
        }

        $this->providers[$provider->code()] = $provider;
    }

    public function has(string $code): bool
    {
        return isset($this->providers[$code]);
    }

    public function get(string $code): ?TaxProviderInterface
    {
        return $this->providers[$code] ?? null;
    }

    /** @return array<string,TaxProviderInterface> */
    public function all(): array
    {
        return $this->providers;
    }
}
