<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Plugin;

use CoreCommerce\Core\Hooks\HookService;

class PluginManager
{
    private string $pluginsPath;
    private array $plugins = [];
    private array $activePlugins = [];
    private HookService $hooks;

    public function __construct(string $pluginsPath, HookService $hooks)
    {
        $this->pluginsPath = $pluginsPath;
        $this->hooks = $hooks;
    }

    public function discover(): void
    {
        if (!is_dir($this->pluginsPath)) {
            return;
        }

        $dirs = scandir($this->pluginsPath);

        foreach ($dirs as $dir) {
            if ($dir === '.' || $dir === '..') {
                continue;
            }

            $pluginPath = $this->pluginsPath . DIRECTORY_SEPARATOR . $dir;

            if (!is_dir($pluginPath)) {
                continue;
            }

            $pluginFile = $pluginPath . DIRECTORY_SEPARATOR . 'plugin.php';

            if (!file_exists($pluginFile)) {
                continue;
            }

            $pluginClass = require_once $pluginFile;

            if (!class_exists($pluginClass)) {
                continue;
            }

            $plugin = new $pluginClass();

            if (!$plugin instanceof PluginInterface) {
                continue;
            }

            $this->plugins[$dir] = [
                'path' => $pluginPath,
                'class' => $pluginClass,
                'instance' => $plugin,
                'active' => false,
            ];
        }
    }

    public function activate(string $name): bool
    {
        if (!isset($this->plugins[$name])) {
            return false;
        }

        $plugin = $this->plugins[$name];

        if ($plugin['active']) {
            return true;
        }

        try {
            $plugin['instance']->activate();
            $plugin['instance']->boot();
            $this->plugins[$name]['active'] = true;
            $this->activePlugins[$name] = $plugin;

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function deactivate(string $name): bool
    {
        if (!isset($this->plugins[$name])) {
            return false;
        }

        $plugin = $this->plugins[$name];

        if (!$plugin['active']) {
            return true;
        }

        try {
            $plugin['instance']->deactivate();
            $this->plugins[$name]['active'] = false;
            unset($this->activePlugins[$name]);

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function boot(): void
    {
        foreach ($this->activePlugins as $name => $plugin) {
            try {
                $plugin['instance']->boot();
            } catch (\Throwable $e) {
            }
        }
    }

    public function getPlugin(string $name): ?PluginInterface
    {
        return $this->plugins[$name]['instance'] ?? null;
    }

    public function getPlugins(): array
    {
        return $this->plugins;
    }

    public function getActivePlugins(): array
    {
        return $this->activePlugins;
    }

    public function isActive(string $name): bool
    {
        return isset($this->activePlugins[$name]);
    }

    public function has(string $name): bool
    {
        return isset($this->plugins[$name]);
    }

    public function register(string $name, PluginInterface $plugin): void
    {
        $this->plugins[$name] = [
            'path' => '',
            'class' => get_class($plugin),
            'instance' => $plugin,
            'active' => false,
        ];
    }
}
