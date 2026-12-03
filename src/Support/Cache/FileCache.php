<?php

namespace App\Support\Cache;

/** File cache: one JSON file per key, written atomically (temp file + rename). */
class FileCache extends AbstractCache
{
    public function __construct(private string $directory, private string $prefix = '')
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $file = $this->path($key);
        $raw = is_file($file) ? @file_get_contents($file) : false;

        if ($raw === false) {
            return $default;
        }

        $entry = json_decode($raw, true);

        if (!is_array($entry) || !isset($entry['e']) || !array_key_exists('v', $entry) || $entry['e'] < time()) {
            @unlink($file);

            return $default;
        }

        return $entry['v'];
    }

    public function set(string $key, mixed $value, int $ttlSeconds): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Cache directory is not writable.');
        }

        $file = $this->path($key);
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';

        if (file_put_contents($tmp, json_encode(['e' => time() + $ttlSeconds, 'v' => $value], JSON_THROW_ON_ERROR), LOCK_EX) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('Cache write failed.');
        }
    }

    public function delete(string $key): void
    {
        @unlink($this->path($key));
    }

    /** Only this cache's own files (prefix + hash + .json, and leftovers of interrupted writes); sub-folders such as compiled templates are not touched. */
    public function clear(): void
    {
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*', GLOB_NOSORT) ?: [] as $file) {
            $name = basename($file);

            if (is_file($file) && str_starts_with($name, $this->prefix) && (str_ends_with($name, '.json') || str_ends_with($name, '.tmp'))) {
                @unlink($file);
            }
        }
    }

    private function path(string $key): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $this->storageKey($this->prefix, $key) . '.json';
    }
}
