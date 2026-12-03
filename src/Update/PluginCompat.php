<?php

namespace App\Update;

use App\Plugins\PluginCatalog;

/**
 * "Will my plugins work with the new core?": the signed manifest of a release may list the lowest plugin versions that work with it
 * (plugins_min). Installed plugins older than that are reported. It is a warning only: the person decides (update or switch off the plugin).
 */
class PluginCompat
{
    public function __construct(private PluginCatalog $catalog)
    {
    }

    /**
     * @param array<string,mixed> $manifest verified manifest
     * @return list<array{slug:string,name:string,version:string,min:string,enabled:bool}>
     */
    public function warnings(array $manifest): array
    {
        $min = $manifest['plugins_min'] ?? [];
        $warnings = [];

        if (!is_array($min) || $min === []) {
            return [];
        }

        try {
            $plugins = $this->catalog->all();
        } catch (\Throwable) {
            return [];
        }

        foreach ($plugins as $slug => $plugin) {
            $manifestOfPlugin = $plugin['manifest'] ?? null;

            if (!isset($min[$slug]) || !is_array($manifestOfPlugin) || !is_string($manifestOfPlugin['version'] ?? null)) {
                continue;
            }

            if (version_compare($manifestOfPlugin['version'], $min[$slug], '<')) {
                $warnings[] = ['slug' => (string) $slug, 'name' => (string) ($manifestOfPlugin['name'] ?? $slug), 'version' => $manifestOfPlugin['version'], 'min' => $min[$slug], 'enabled' => (bool) ($plugin['enabled'] ?? false)];
            }
        }

        return $warnings;
    }
}
