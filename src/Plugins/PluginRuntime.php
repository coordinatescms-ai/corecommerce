<?php

namespace App\Plugins;

use CoreCommerce\Core\Plugin\PluginInterface;
use CoreCommerce\Core\Plugin\PluginManager;

/**
 * Loads the enabled plugins of a request. Only the files of enabled, valid, compatible plugins are ever included:
 * a disabled plugin's code never runs. A plugin that fails to load is skipped and logged, the shop keeps working.
 */
class PluginRuntime
{
    /** @var array<string,string> entry file => class name: require_once returns the class only the first time */
    private static array $classes = [];
    private bool $loaded = false;
    /** @var array<string,PluginInterface> */
    private array $instances = [];

    public function __construct(private PluginCatalog $catalog, private PluginRepository $repository, private PluginManager $manager, private ?\App\Licensing\LicenseService $licenses = null)
    {
    }

    /** @return array<string,PluginInterface> slug => plugin */
    public function load(): array
    {
        if ($this->loaded) {
            return $this->instances;
        }

        $this->loaded = true;

        foreach ($this->repository->enabledSlugs() as $slug) {
            $entry = $this->catalog->find($slug);

            if ($entry === null || $entry['manifest'] === null || !$entry['compatible']) {
                continue;
            }

            if ($entry['manifest']['paid'] && $this->licenses !== null && !$this->licenses->allowsRun($slug, $entry['manifest']['license_grace_days'])) {
                error_log("Plugin \"{$slug}\" is paid and has no valid license for this domain: not loaded.");
                continue;
            }

            try {
                $plugin = $this->instantiate($entry);
                $this->manager->register($slug, $plugin);
                $this->instances[$slug] = $plugin;
                $plugin->boot();
                PluginExtensions::apply($slug, $plugin);
            } catch (\Throwable $e) {
                error_log("Plugin \"{$slug}\" was not loaded: " . $e->getMessage());
                unset($this->instances[$slug]);
            }
        }

        return $this->instances;
    }

    /**
     * Includes the entry file of a plugin and creates its object. Used on enabling too, to check the plugin before it is switched on.
     *
     * @throws \RuntimeException
     */
    public function instantiate(array $entry): PluginInterface
    {
        $file = $entry['path'] . DIRECTORY_SEPARATOR . ManifestReader::ENTRY;

        if (!is_file($file)) {
            throw new \RuntimeException('Entry file ' . ManifestReader::ENTRY . ' is missing.');
        }

        $class = require_once $file;

        if ($class === true) {
            $class = self::$classes[$file] ?? null; // already included in this request
        }

        if (!is_string($class) || !class_exists($class)) {
            throw new \RuntimeException('plugin.php must return the name of the plugin class.');
        }

        self::$classes[$file] = $class;

        $plugin = new $class();

        if (!$plugin instanceof PluginInterface) {
            throw new \RuntimeException('The plugin class must implement PluginInterface.');
        }

        return $plugin;
    }
}
