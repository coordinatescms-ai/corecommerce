<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Hooks;

class HookRegistry
{
    private static array $hooks = [];

    public static function register(string $name, callable $callback, int $priority = 10): void
    {
        if (!isset(self::$hooks[$name])) {
            self::$hooks[$name] = [];
        }

        self::$hooks[$name][] = [
            'callback' => $callback,
            'priority' => $priority,
        ];

        usort(self::$hooks[$name], function ($a, $b) {
            return $a['priority'] <=> $b['priority'];
        });
    }

    public static function get(string $name): array
    {
        return self::$hooks[$name] ?? [];
    }

    public static function has(string $name): bool
    {
        return isset(self::$hooks[$name]) && !empty(self::$hooks[$name]);
    }

    public static function clear(string $name = null): void
    {
        if ($name === null) {
            self::$hooks = [];
        } else {
            unset(self::$hooks[$name]);
        }
    }

    public static function remove(string $name, callable $callback): void
    {
        if (!isset(self::$hooks[$name])) {
            return;
        }

        foreach (self::$hooks[$name] as $key => $hook) {
            if ($hook['callback'] === $callback) {
                unset(self::$hooks[$name][$key]);
                self::$hooks[$name] = array_values(self::$hooks[$name]);
                break;
            }
        }
    }

    public static function getAll(): array
    {
        return self::$hooks;
    }
}
