<?php

namespace App\Plugins;

use App\Admin\AdminMenu;
use App\Modules\ModuleLoader;
use App\Plugins\Capabilities\ProvidesAdminMenu;
use App\Plugins\Capabilities\ProvidesAssets;
use App\Plugins\Capabilities\ProvidesMigrations;
use App\Plugins\Capabilities\ProvidesRoutes;
use App\Plugins\Capabilities\ProvidesTranslations;
use App\Plugins\Capabilities\ProvidesViews;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Plugin\PluginInterface;

/**
 * What an enabled plugin may add to the shop besides its own code: routes, an admin section, templates, translations,
 * public files and tables (the Provides* interfaces). Called by PluginRuntime right after plugin->boot().
 * Plugins that implement none of them (payment and delivery plugins) are not affected.
 */
final class PluginExtensions
{
    /** @var array<string,string> slug => folder of public files */
    private static array $assets = [];

    public static function apply(string $slug, PluginInterface $plugin): void
    {
        if ($plugin instanceof ProvidesTranslations && ($lang = $plugin->langPath()) !== null && is_dir($lang)) {
            Application::getInstance()->make('translator')->addPath($lang);
        }

        if ($plugin instanceof ProvidesViews) {
            ModuleLoader::views($plugin->viewsNamespace(), $plugin->viewsPath());
        }

        if ($plugin instanceof ProvidesAssets && is_dir($plugin->assetsPath())) {
            self::$assets[$slug] = $plugin->assetsPath();
        }

        if ($plugin instanceof ProvidesAdminMenu) {
            $menu = $plugin->adminMenu();
            AdminMenu::add((string) ($menu['key'] ?? ''), (string) ($menu['route'] ?? ''), (string) ($menu['icon'] ?? 'plugins'));
        }

        if ($plugin instanceof ProvidesMigrations && self::inAdmin()) {
            // A new version of the plugin may bring new files: they are run when an administrator opens the admin panel.
            $result = PluginMigrations::run($slug, $plugin);

            if ($result['failed'] !== null) {
                error_log("Plugin \"{$slug}\" migration {$result['failed']} failed.");
            }
        }

        if ($plugin instanceof ProvidesRoutes) {
            $plugin->registerRoutes();
        }
    }

    /** Folder of the public files of an enabled plugin, or null. */
    public static function assetsOf(string $slug): ?string
    {
        return self::$assets[$slug] ?? null;
    }

    private static function inAdmin(): bool
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

        return $path === '/admin' || str_starts_with($path, '/admin/');
    }
}
