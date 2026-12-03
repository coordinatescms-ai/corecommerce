<?php

namespace App\Update;

/**
 * "Can this package be installed here?": the checks done before anything is changed. It compares the files of a verified
 * manifest with the files on disk (new / changed / unchanged / to remove) and checks the server: PHP version, extensions,
 * write access to every file that would be replaced, free space for the new files and the backup, no update in progress.
 */
class Preflight
{
    private string $root;

    public function __construct(?string $root = null, private ?UpdateStorage $storage = null, private ?UpdateInstalled $installed = null)
    {
        $this->root = rtrim($root ?? UpdatePaths::root(), '/\\');
        $this->storage ??= new UpdateStorage();
        $this->installed ??= new UpdateInstalled($this->storage);
    }

    /**
     * @param array<string,mixed> $manifest verified manifest (files, removed, min_php)
     * @return array{ok:bool,checks:list<array{id:string,ok:bool,detail:?string}>,counts:array{total:int,new:int,changed:int,unchanged:int,removed:int,bytes:int}}
     */
    public function run(array $manifest, string $source, string $phpVersion = PHP_VERSION): array
    {
        $counts = ['total' => 0, 'new' => 0, 'changed' => 0, 'unchanged' => 0, 'removed' => 0, 'bytes' => 0];
        $touched = [];

        foreach ($manifest['files'] as $path => $info) {
            $counts['total']++;
            $absolute = $this->root . '/' . $path;

            if (!file_exists($absolute) && !is_link($absolute)) {
                $counts['new']++;
                $counts['bytes'] += $info['size'];
                $touched[] = [$path, true];
            } elseif (!is_link($absolute) && is_file($absolute) && hash_file('sha256', $absolute) === $info['sha256']) {
                $counts['unchanged']++;
            } else {
                $counts['changed']++;
                $counts['bytes'] += $info['size'];
                $touched[] = [$path, false];
            }
        }

        foreach ($this->installed->removedFor($manifest) as $path) {
            if (file_exists($this->root . '/' . $path) || is_link($this->root . '/' . $path)) {
                $counts['removed']++;
                $touched[] = [$path, false];
            }
        }

        $checks = [];
        $checks[] = $this->check('php', version_compare($phpVersion, (string) $manifest['min_php'], '>='), $phpVersion . ' / ' . $manifest['min_php']);
        $checks[] = $this->check('zip', class_exists(\ZipArchive::class), null);
        $checks[] = $this->check('sodium', function_exists('sodium_crypto_sign_verify_detached'), null);

        if ($source === UpdateSettings::SOURCE_REMOTE) {
            $checks[] = $this->check('curl', function_exists('curl_init'), null);
        }

        $checks[] = $this->check('lock', !$this->storage->locked(), null);
        $checks[] = $this->writable($touched);
        $checks[] = $this->disk($counts['bytes']);

        return ['ok' => !in_array(false, array_column($checks, 'ok'), true), 'checks' => $checks, 'counts' => $counts];
    }

    /** @return array{id:string,ok:bool,detail:?string} */
    private function check(string $id, bool $ok, ?string $detail): array
    {
        return ['id' => $id, 'ok' => $ok, 'detail' => $detail];
    }

    /**
     * Every file that would be replaced or removed, and the folder of every new file, must be writable and inside the
     * project (a link that leads elsewhere is refused: writing through it could leave the project).
     *
     * @param list<array{0:string,1:bool}> $touched [path, is new]
     * @return array{id:string,ok:bool,detail:?string}
     */
    private function writable(array $touched): array
    {
        $rootReal = realpath($this->root) ?: $this->root;
        $dirs = [];
        $bad = [];

        $storage = $this->storage->base();
        $folder = is_dir($storage) ? $storage : dirname($storage);

        if (!is_writable($folder)) {
            $bad[] = 'storage/updates';
        }

        foreach ($touched as [$path, $isNew]) {
            $absolute = $this->root . '/' . $path;

            if (!$isNew && (is_link($absolute) || !is_writable($absolute))) {
                $bad[] = $path;
                continue;
            }

            $dir = dirname($absolute);

            while (!is_dir($dir) && $dir !== dirname($dir)) {
                $dir = dirname($dir);
            }

            if (!isset($dirs[$dir])) {
                $real = realpath($dir);
                $dirs[$dir] = $real !== false && (str_starts_with($real . '/', $rootReal . '/') || str_starts_with(str_replace('\\', '/', $real) . '/', str_replace('\\', '/', $rootReal) . '/')) && is_writable($dir);
            }

            if (!$dirs[$dir]) {
                $bad[] = $path;
            }
        }

        $bad = array_values(array_unique($bad));

        return $this->check('writable', $bad === [], $bad === [] ? null : count($bad) . ': ' . implode(', ', array_slice($bad, 0, 5)));
    }

    /** @return array{id:string,ok:bool,detail:?string} */
    private function disk(int $bytes): array
    {
        $need = 3 * $bytes + 20 * 1048576; // the unpacked new files + the backup of the old ones + the new files in place + a reserve
        $free = @disk_free_space($this->root);

        if ($free === false) {
            return $this->check('disk', true, null);
        }

        return $this->check('disk', $free >= $need, number_format($free / 1048576, 0, '.', '') . ' MB / ' . number_format($need / 1048576, 0, '.', '') . ' MB');
    }
}
