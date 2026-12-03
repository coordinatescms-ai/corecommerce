<?php

namespace App\Payment;

/** Payment gateways known in this request: the built-in one and those added by plugins. */
class GatewayRegistry
{
    /** @var array<string,PaymentGatewayInterface> */
    private array $gateways = [];

    public function __construct()
    {
        $this->register(new OfflineGateway());
    }

    public function register(PaymentGatewayInterface $gateway): void
    {
        $code = $gateway->code();

        if (!preg_match('/^[a-z0-9_]{2,40}$/', $code)) {
            throw new \InvalidArgumentException("Invalid gateway code \"{$code}\".");
        }

        if (isset($this->gateways[$code])) {
            throw new \LogicException("Gateway \"{$code}\" is already registered.");
        }

        $this->gateways[$code] = $gateway;
    }

    public function has(string $code): bool
    {
        return isset($this->gateways[$code]);
    }

    public function get(string $code): PaymentGatewayInterface
    {
        return $this->gateways[$code] ?? throw new \OutOfBoundsException("Unknown gateway \"{$code}\".");
    }

    /** Does a method with this gateway take the money online? Unknown gateway: no. */
    public function isOnline(string $code): bool
    {
        return isset($this->gateways[$code]) && $this->gateways[$code]->isOnline();
    }

    /** @return array<string,PaymentGatewayInterface> */
    public function all(): array
    {
        return $this->gateways;
    }
}
