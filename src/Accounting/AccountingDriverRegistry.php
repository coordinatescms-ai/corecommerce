<?php

declare(strict_types=1);

namespace App\Accounting;

/**
 * The accounting drivers that are available: the built-in "none" and those a plugin adds with register().
 * active() is the one chosen in the configuration (ACCOUNTING_DRIVER / config 'accounting.driver'); an unknown or failing driver is logged and "none" is used.
 */
class AccountingDriverRegistry
{
    public const NONE = 'none';
    public const JOB = 'accounting.event';

    /** @var array<string, callable(): AccountingProviderInterface> */
    private array $factories = [];
    private ?AccountingProviderInterface $active = null;

    /** @param callable(): ?string $configured returns the chosen code (read lazily) */
    public function __construct(private $configured)
    {
    }

    /** @param callable(): AccountingProviderInterface $factory */
    public function register(string $code, callable $factory): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $code)) {
            throw new \InvalidArgumentException('Invalid accounting driver code.');
        }

        if ($code === self::NONE || isset($this->factories[$code])) {
            throw new \LogicException('Accounting driver "' . $code . '" is already registered.');
        }

        $this->factories[$code] = $factory;
        $this->active = null;
    }

    public function has(string $code): bool
    {
        return $code === self::NONE || isset($this->factories[$code]);
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_merge([self::NONE], array_keys($this->factories));
    }

    public function active(): AccountingProviderInterface
    {
        if ($this->active !== null) {
            return $this->active;
        }

        $code = trim((string) ($this->configured)());

        if ($code === '' || $code === self::NONE) {
            return $this->active = new NullAccountingProvider();
        }

        if (!isset($this->factories[$code])) {
            \App\Logging\Logger::default()->warning("Accounting driver \"{$code}\" is not installed: nothing is sent to accounting.");

            return $this->active = new NullAccountingProvider();
        }

        try {
            return $this->active = ($this->factories[$code])();
        } catch (\Throwable $e) {
            \App\Logging\Logger::default()->error("Accounting driver \"{$code}\" failed to start: nothing is sent to accounting.", ['exception' => $e]);

            return $this->active = new NullAccountingProvider();
        }
    }

    /** True when a real driver (not "none") is the active one. */
    public function enabled(): bool
    {
        return $this->active()->driver() !== self::NONE;
    }
}
