<?php

namespace App\Support\Queue;

/** job type => handler. Handlers are created lazily (a factory), so unused ones cost nothing. */
class JobRegistry
{
    /** @var array<string,callable():JobHandlerInterface> */
    private array $factories = [];

    public function register(string $type, callable $factory): void
    {
        if (!preg_match('/^[a-z0-9_.:-]{1,100}$/', $type)) {
            throw new \InvalidArgumentException('Invalid job type.');
        }

        $this->factories[$type] = $factory;
    }

    public function handler(string $type): JobHandlerInterface
    {
        if (!isset($this->factories[$type])) {
            throw new \RuntimeException("No handler for job type {$type}.");
        }

        return ($this->factories[$type])();
    }

    public function has(string $type): bool
    {
        return isset($this->factories[$type]);
    }
}
