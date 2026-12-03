<?php

namespace App\Cron;

/**
 * Which script files a cron task may run. A task row keeps the path of its script, and the admin can change it,
 * so the path is never trusted: it must be a *.php file inside scripts/cron (a file deployed with the shop), or the
 * script that the task registered by a plugin brings itself. The generic scripts/cron/run_task.php is only for registered tasks.
 */
final class CronScripts
{
    public const DIR = 'scripts/cron';

    /** @return array<int,string> scripts that can be chosen for any task, relative to the project root */
    public static function available(): array
    {
        $root = realpath(BASE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::DIR));
        $list = [];

        if ($root === false) {
            return $list;
        }

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                continue;
            }

            $relative = self::DIR . '/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));

            if ($relative !== CronTaskInterface::GENERIC_SCRIPT && CronRegistry::scriptIsSafe($relative)) {
                $list[] = $relative;
            }

            if (count($list) >= 200) {
                break;
            }
        }

        sort($list);

        return $list;
    }

    /** @param string|null $registered the script of the registered task of this code, if there is one */
    public static function isAllowed(string $script, ?string $registered = null): bool
    {
        if (!CronRegistry::scriptIsSafe($script)) {
            return false;
        }

        if ($registered !== null && $script === $registered) {
            return true;
        }

        return in_array($script, self::available(), true);
    }

    /** The absolute path of a script, only inside the project and only an existing file. */
    public static function resolve(string $relative): ?string
    {
        if (!CronRegistry::scriptIsSafe($relative)) {
            return null;
        }

        $path = realpath(BASE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));
        $root = realpath(BASE_PATH);

        return $path !== false && $root !== false && is_file($path) && str_starts_with($path, $root . DIRECTORY_SEPARATOR) ? $path : null;
    }
}
