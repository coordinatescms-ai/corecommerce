<?php

namespace App\Plugins;

/** Plugins found on disk (one folder = one plugin, with plugin.json), with their state. */
class PluginCatalog
{
    public function __construct(private string $pluginsDir, private PluginRepository $repository)
    {
    }

    /**
     * @return array<string,array{slug:string,path:string,manifest:?array,error:?string,params:array,enabled:bool,compatible:bool}>
     */
    public function all(): array
    {
        $list = [];

        foreach (is_dir($this->pluginsDir) ? (scandir($this->pluginsDir) ?: []) : [] as $dir) {
            $path = $this->pluginsDir . DIRECTORY_SEPARATOR . $dir;

            if ($dir[0] === '.' || !is_dir($path) || is_link($path)) {
                continue;
            }

            $list[$dir] = $this->describe($dir);
        }

        ksort($list);

        return $list;
    }

    /** @return array<string,mixed>|null null when there is no such plugin (or the slug is not a valid folder name) */
    public function find(string $slug): ?array
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $slug) || !is_dir($this->pluginsDir . DIRECTORY_SEPARATOR . $slug) || is_link($this->pluginsDir . DIRECTORY_SEPARATOR . $slug)) {
            return null;
        }

        return $this->describe($slug);
    }

    public function pluginsDir(): string
    {
        return $this->pluginsDir;
    }

    public static function isCompatible(array $manifest): bool
    {
        return version_compare(CoreVersion::current(), $manifest['requires_core'], '>=');
    }

    private function describe(string $dir): array
    {
        $path = $this->pluginsDir . DIRECTORY_SEPARATOR . $dir;
        $read = ManifestReader::readDir($path);

        return [
            'slug' => $dir,
            'path' => $path,
            'manifest' => $read['manifest'],
            'error' => $read['error'],
            'params' => $read['params'],
            'enabled' => $this->repository->isEnabled($dir),
            'compatible' => $read['manifest'] !== null && self::isCompatible($read['manifest']),
        ];
    }
}
