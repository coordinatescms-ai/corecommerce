<?php

namespace App\Delivery;

use App\Delivery\Contracts\CarrierInterface;

/** All delivery services known in this request: the built-in ones and those from plugins. */
class CarrierRegistry
{
    /** @var array<string,CarrierInterface> */
    private array $carriers = [];
    /** @var array<string,true> */
    private array $builtin = [];

    /** @param bool $builtin true for the carriers shipped with the core (they have no plugin card on the Delivery tab) */
    public function register(CarrierInterface $carrier, bool $builtin = false): void
    {
        $code = $carrier->code();

        if (!preg_match('/^[a-z0-9_]{2,40}$/', $code)) {
            throw new \InvalidArgumentException("Invalid carrier code \"{$code}\".");
        }

        if (isset($this->carriers[$code])) {
            throw new \LogicException("Carrier \"{$code}\" is already registered.");
        }

        $this->carriers[$code] = $carrier;

        if ($builtin) {
            $this->builtin[$code] = true;
        }
    }

    public function isBuiltin(string $code): bool
    {
        return isset($this->builtin[$code]);
    }

    public function has(string $code): bool
    {
        return isset($this->carriers[$code]);
    }

    public function get(string $code): CarrierInterface
    {
        return $this->carriers[$code] ?? throw new \OutOfBoundsException("Unknown carrier \"{$code}\".");
    }

    /** @return array<string,CarrierInterface> */
    public function all(): array
    {
        return $this->carriers;
    }
}
