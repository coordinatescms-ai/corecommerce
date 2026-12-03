<?php

namespace App\Services;

use App\Support\Cache\CacheInterface;

/**
 * The "Clear cache" button of the admin: the application cache (reports, directories, tariffs...), the compiled templates
 * and, when it is available, the PHP opcode cache. Sessions, uploads, logs, the queue and the database are never touched.
 */
class CacheClearService
{
    public function __construct(private CacheInterface $cache)
    {
    }

    /** @return array{app:bool,views:int,opcache:bool} */
    public function clear(): array
    {
        $result = ['app' => true, 'views' => 0, 'opcache' => false];

        try {
            $this->cache->clear();
        } catch (\Throwable $e) {
            error_log('Cache was not cleared: ' . $e->getMessage());
            $result['app'] = false;
        }

        $result['views'] = $this->clearCompiledViews(STORAGE_PATH . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'views');

        // the code of the shop itself is not changed by this button, so a failed reset is no error
        if (function_exists('opcache_reset') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN)) {
            $result['opcache'] = (bool) @opcache_reset();
        }

        return $result;
    }

    /** Removes the compiled Twig files inside the given folder only (Twig compiles them again on demand). */
    private function clearCompiledViews(string $directory): int
    {
        $root = realpath($directory);
        $base = realpath(STORAGE_PATH . DIRECTORY_SEPARATOR . 'cache');
        $removed = 0;

        if ($root === false || $base === false || !str_starts_with($root, $base . DIRECTORY_SEPARATOR)) {
            return 0;
        }

        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($items as $item) {
            if ($item->isLink()) {
                continue;
            }

            if ($item->isFile() && @unlink($item->getPathname())) {
                $removed++;
            } elseif ($item->isDir()) {
                @rmdir($item->getPathname());
            }
        }

        return $removed;
    }
}
