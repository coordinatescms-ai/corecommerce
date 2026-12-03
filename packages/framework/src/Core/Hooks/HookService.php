<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Hooks;

class HookService
{
    private HookRegistry $registry;

    public function __construct(HookRegistry $registry)
    {
        $this->registry = $registry;
    }

    public function add(string $name, callable $callback, int $priority = 10): void
    {
        $this->registry->register($name, $callback, $priority);
    }

    public function do(string $name, ...$args): void
    {
        $hooks = $this->registry->get($name);

        foreach ($hooks as $hook) {
            call_user_func_array($hook['callback'], $args);
        }
    }

    public function apply(string $name, mixed $value, ...$args): mixed
    {
        $hooks = $this->registry->get($name);

        foreach ($hooks as $hook) {
            $value = call_user_func_array($hook['callback'], array_merge([$value], $args));
        }

        return $value;
    }

    public function filter(string $name, mixed $value, ...$args): mixed
    {
        return $this->apply($name, $value, ...$args);
    }

    public function has(string $name): bool
    {
        return $this->registry->has($name);
    }

    public function remove(string $name, callable $callback): void
    {
        $this->registry->remove($name, $callback);
    }

    public function clear(string $name = null): void
    {
        $this->registry->clear($name);
    }

    public function before(string $name, callable $callback, int $priority = 10): void
    {
        $this->add("before_{$name}", $callback, $priority);
    }

    public function after(string $name, callable $callback, int $priority = 10): void
    {
        $this->add("after_{$name}", $callback, $priority);
    }

    public function runBefore(string $name, ...$args): void
    {
        $this->do("before_{$name}", ...$args);
    }

    public function runAfter(string $name, ...$args): void
    {
        $this->do("after_{$name}", ...$args);
    }
}
