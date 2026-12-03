<?php

declare(strict_types=1);

namespace App\Inventory;

/**
 * The stock drivers that are available: the built-in "local" and those a plugin adds with register().
 * active() is the one chosen in the configuration (INVENTORY_DRIVER / config 'inventory.driver'). A driver that is unknown or fails to start
 * does not stop the shop: the error is logged and the local warehouse is used.
 */
class InventoryDriverRegistry
{
    public const LOCAL = 'local';

    /** @var array<string, callable(): InventoryProviderInterface> */
    private array $factories = [];
    private ?InventoryProviderInterface $active = null;
    private ?InventoryProviderInterface $local = null;

    /**
     * @param callable(): InventoryProviderInterface $localFactory
     * @param callable(): ?string $configured returns the chosen code (read lazily, when the first driver is needed)
     */
    public function __construct(private $localFactory, private $configured)
    {
    }

    /** @param callable(): InventoryProviderInterface $factory called once, when the driver is chosen */
    public function register(string $code, callable $factory): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $code)) {
            throw new \InvalidArgumentException('Invalid inventory driver code.');
        }

        if ($code === self::LOCAL || isset($this->factories[$code])) {
            throw new \LogicException('Inventory driver "' . $code . '" is already registered.');
        }

        $this->factories[$code] = $factory;
        $this->active = null;
    }

    public function has(string $code): bool
    {
        return $code === self::LOCAL || isset($this->factories[$code]);
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_merge([self::LOCAL], array_keys($this->factories));
    }

    /** The built-in driver (an adapter that extends LocalInventoryDecorator wraps this one). */
    public function local(): InventoryProviderInterface
    {
        return $this->local ??= ($this->localFactory)();
    }

    public function active(): InventoryProviderInterface
    {
        if ($this->active !== null) {
            return $this->active;
        }

        $code = trim((string) ($this->configured)());

        if ($code === '' || $code === self::LOCAL) {
            return $this->active = $this->local();
        }

        if (!isset($this->factories[$code])) {
            \App\Logging\Logger::default()->warning("Inventory driver \"{$code}\" is not installed: the local warehouse is used.");

            return $this->active = $this->local();
        }

        try {
            return $this->active = ($this->factories[$code])();
        } catch (\Throwable $e) {
            \App\Logging\Logger::default()->error("Inventory driver \"{$code}\" failed to start: the local warehouse is used.", ['exception' => $e]);

            return $this->active = $this->local();
        }
    }
}
