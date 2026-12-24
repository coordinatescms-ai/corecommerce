<?php

declare(strict_types=1);

namespace App\View;

/**
 * A list for the templates that is loaded the first time something reads it. A template uses it like an array
 * (for, length, "is empty", [key]). When loading fails, the error goes to the log and the list is empty.
 *
 * @implements \IteratorAggregate<array-key, mixed>
 * @implements \ArrayAccess<array-key, mixed>
 */
final class LazyList implements \IteratorAggregate, \Countable, \ArrayAccess
{
    /** @var array<array-key, mixed>|null */
    private ?array $items = null;

    /** @param \Closure(): array<array-key, mixed> $load */
    public function __construct(private \Closure $load, private string $failureMessage = 'A list could not be loaded')
    {
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->items());
    }

    public function count(): int
    {
        return count($this->items());
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->items()[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->items()[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('The list is read only.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('The list is read only.');
    }

    /** @return array<array-key, mixed> */
    private function items(): array
    {
        if ($this->items === null) {
            try {
                $this->items = ($this->load)();
            } catch (\Throwable $e) {
                error_log($this->failureMessage . ': ' . $e->getMessage());
                $this->items = [];
            }
        }

        return $this->items;
    }
}
