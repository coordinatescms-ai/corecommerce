<?php

namespace App\Modules;

use CoreCommerce\Core\Application;

/**
 * Loads the modules found in the modules/ folder. A module is a folder modules/<Name>/ with module.json
 * {"name":"Mailer","version":"1.0.0","class":"Modules\\Mailer\\MailerModule"} and its classes in src/ (namespace Modules\<Name>\).
 * The folder is present = the module is connected; remove the folder and the core works without it.
 * A module that is broken is skipped and logged: the shop keeps working.
 */
final class ModuleLoader
{
    /** @var array<string,ModuleInterface> name => module */
    private static array $modules = [];
    /** @var array<string,string> Twig namespace => folder */
    private static array $views = [];

    /** A module's templates: shown in Twig as "@namespace/file.twig". Call it from register() or boot(). */
    public static function views(string $namespace, string $dir): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $namespace) && is_dir($dir)) {
            self::$views[$namespace] = $dir;
        }
    }

    /** Gives the modules' templates to the Twig loader. Call it after the theme is applied (the theme replaces the loader). */
    public static function applyViews(\Twig\Loader\FilesystemLoader $loader): void
    {
        foreach (self::$views as $namespace => $dir) {
            $loader->addPath($dir, $namespace);
        }
    }

    /** Finds the modules, registers their autoloading and calls register(). */
    public static function register(Application $app, string $path): void
    {
        foreach (glob(rtrim($path, '/\\') . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);

            try {
                $module = self::open($dir, $name);

                if ($module === null) {
                    continue;
                }

                $module->register($app);
                self::$modules[$name] = $module;
            } catch (\Throwable $e) {
                error_log("Module \"{$name}\" was not loaded: " . $e->getMessage());
            }
        }
    }

    public static function boot(Application $app): void
    {
        foreach (self::$modules as $name => $module) {
            try {
                $module->boot($app);
            } catch (\Throwable $e) {
                error_log("Module \"{$name}\" failed to boot: " . $e->getMessage());
            }
        }
    }

    /** @return list<string> the names of the loaded modules */
    public static function names(): array
    {
        return array_keys(self::$modules);
    }

    private static function open(string $dir, string $name): ?ModuleInterface
    {
        $file = $dir . DIRECTORY_SEPARATOR . 'module.json';

        if (!preg_match('/^[A-Z][A-Za-z0-9]{0,31}$/', $name) || !is_file($file)) {
            return null;
        }

        $manifest = json_decode((string) file_get_contents($file), true);
        $class = is_array($manifest) ? ($manifest['class'] ?? null) : null;
        $prefix = 'Modules\\' . $name . '\\';

        if (($manifest['name'] ?? null) !== $name || !is_string($class) || !str_starts_with($class, $prefix)) {
            throw new \RuntimeException('module.json is not valid.');
        }

        $src = $dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        spl_autoload_register(static function (string $requested) use ($prefix, $src): void {
            if (str_starts_with($requested, $prefix)) {
                $path = $src . str_replace('\\', DIRECTORY_SEPARATOR, substr($requested, strlen($prefix))) . '.php';

                if (is_file($path)) {
                    require_once $path;
                }
            }
        });

        if (!class_exists($class) || !is_subclass_of($class, ModuleInterface::class)) {
            throw new \RuntimeException('The entry class does not implement ModuleInterface.');
        }

        return new $class();
    }
}
