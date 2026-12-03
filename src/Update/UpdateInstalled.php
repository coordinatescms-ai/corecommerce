<?php

namespace App\Update;

/**
 * storage/updates/installed.json: the files (and their sha256) the last installed package put on this shop.
 * It answers two questions the next update cannot answer from the package alone:
 *  - which core file no longer exists in the new version and must be deleted (it was installed before, it is not in the new list);
 *  - which core file was changed by hand since the last update (its hash differs from the installed one), so the person can be told.
 * Only files listed here (and inside the managed zones) are ever deleted: a file the person added is never touched.
 */
final class UpdateInstalled
{
    public function __construct(private UpdateStorage $storage)
    {
    }

    private function file(): string
    {
        return $this->storage->base() . DIRECTORY_SEPARATOR . 'installed.json';
    }

    /** @return array{version:string,files:array<string,string>}|null path => sha256 */
    public function read(): ?array
    {
        $json = is_file($this->file()) && filesize($this->file()) < 16 * 1048576 ? file_get_contents($this->file()) : false;
        $data = is_string($json) ? json_decode($json, true, 4) : null;

        if (!is_array($data) || !is_string($data['version'] ?? null) || !is_array($data['files'] ?? null)) {
            return null;
        }

        $files = [];

        foreach ($data['files'] as $path => $hash) {
            if (is_string($path) && is_string($hash) && preg_match('/^[a-f0-9]{64}$/', $hash) && UpdatePaths::isManaged($path)) {
                $files[$path] = $hash;
            }
        }

        return ['version' => $data['version'], 'files' => $files];
    }

    /** @param array<string,array{sha256:string,size:int}> $files manifest files */
    public function save(string $version, array $files): void
    {
        $list = [];

        foreach ($files as $path => $info) {
            $list[$path] = $info['sha256'];
        }

        if (!is_dir($this->storage->base()) && !@mkdir($this->storage->base(), 0750, true) && !is_dir($this->storage->base())) {
            throw new \RuntimeException('updates_error_storage');
        }

        $tmp = $this->file() . '.tmp';

        if (@file_put_contents($tmp, json_encode(['version' => $version, 'files' => $list], JSON_UNESCAPED_SLASHES), LOCK_EX) === false || !@rename($tmp, $this->file())) {
            @unlink($tmp);

            throw new \RuntimeException('updates_error_storage');
        }
    }

    /**
     * Files to delete: the "removed" list of the package plus every file of the previous installation that the new package no longer has.
     *
     * @param array<string,mixed> $manifest verified manifest
     * @return list<string>
     */
    public function removedFor(array $manifest): array
    {
        $removed = [];

        foreach ($manifest['removed'] ?? [] as $path) {
            if (is_string($path) && UpdatePaths::isManaged($path) && !isset($manifest['files'][$path])) {
                $removed[$path] = true;
            }
        }

        foreach (array_keys($this->read()['files'] ?? []) as $path) {
            if (!isset($manifest['files'][$path])) {
                $removed[$path] = true;
            }
        }

        $list = array_keys($removed);
        sort($list, SORT_STRING);

        return $list;
    }
}
