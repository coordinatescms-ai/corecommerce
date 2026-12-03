<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Http;

/**
 * A read-only set of values from the outside ($_GET, $_POST, ...). Typed getters never throw and never
 * return a wrong type: a value of an unexpected type (for example an array where text is expected,
 * `?q[]=x`) gives the default instead of a PHP warning or a type error.
 */
final class ParameterBag
{
    /** @param array<array-key, mixed> $items */
    public function __construct(private readonly array $items = [])
    {
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->items);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->items[$key] ?? $default;
    }

    /** Text only: anything that is not a string gives the default. */
    public function string(string $key, string $default = ''): string
    {
        $value = $this->items[$key] ?? null;

        return is_string($value) ? $value : $default;
    }

    /** A whole number from a number or from numeric text; anything else gives the default. */
    public function int(string $key, int $default = 0): int
    {
        $value = $this->items[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\s*[+-]?\d+\s*$/', $value) === 1) {
            return (int) $value;
        }

        return $default;
    }

    /** Text or null: a value of any other type (an array, a missing key) gives null. */
    public function nullableString(string $key): ?string
    {
        $value = $this->items[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** Same as `(int) ($_GET[$key] ?? $default)` for text and numbers; arrays give the default. */
    public function toInt(string $key, int $default = 0): int
    {
        $value = $this->items[$key] ?? null;

        return is_scalar($value) ? (int) $value : $default;
    }

    /** A positive page-like number: digits only, at most $maxLength of them, otherwise the default. */
    public function digits(string $key, int $default = 1, int $maxLength = 6): int
    {
        $value = $this->items[$key] ?? null;

        return is_string($value) && ctype_digit($value) && strlen($value) <= $maxLength ? (int) $value : $default;
    }

    /**
     * Text that is one of the allowed values (strict comparison); anything else gives the default.
     *
     * @param list<string> $allowed
     */
    public function oneOf(string $key, array $allowed, ?string $default = ''): ?string
    {
        $value = $this->items[$key] ?? null;

        return is_string($value) && in_array($value, $allowed, true) ? $value : $default;
    }

    /** Checkbox-like flag: "1", "on", "true", "yes" and boolean true are true. */
    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->items[$key] ?? null;

        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value) || is_int($value)) {
            return in_array(strtolower((string) $value), ['1', 'on', 'true', 'yes'], true);
        }

        return $default;
    }

    /** @return array<array-key, mixed> An array value, otherwise the default. */
    public function array(string $key, array $default = []): array
    {
        $value = $this->items[$key] ?? null;

        return is_array($value) ? $value : $default;
    }

    /** @return array<array-key, mixed> */
    public function all(): array
    {
        return $this->items;
    }

    /** @return array<array-key, string> Only the text values (arrays are dropped). */
    public function strings(): array
    {
        return array_filter($this->items, 'is_string');
    }
}
