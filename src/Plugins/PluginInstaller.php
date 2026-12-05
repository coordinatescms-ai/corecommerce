<?php

namespace App\Plugins;

/**
 * Installs a plugin from a zip. A plugin is PHP code that runs with the full rights of the shop, so only an
 * administrator may install one, and only from a source he trusts; this class protects against broken and
 * hostile ARCHIVES (path traversal, symlinks, zip bombs, stray file types), not against hostile plugin code.
 */
class PluginInstaller
{
    public const MAX_ENTRIES = 3000;
    public const MAX_UNPACKED = 52428800; // 50 MB
    public const MAX_DEPTH = 12;
    private const EXTENSIONS = ['php', 'json', 'twig', 'css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico', 'md', 'txt', 'html', 'sql', 'xml', 'yml', 'yaml', 'woff', 'woff2', 'ttf'];
    private const BARE_NAMES = ['LICENSE', 'README', 'CHANGELOG', 'NOTICE'];
    private const SKIPPED = ['.DS_Store', 'Thumbs.db'];

    public function __construct(private PluginCatalog $catalog, private string $tmpDir, private ?\App\Licensing\LicenseService $licenses = null)
    {
    }

    /**
     * @return array{ok: bool, slug: ?string, updated: bool, error: ?string, params: array}
     */
    public function install(string $zipPath): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return $this->fail('error_plugin_zip_unavailable');
        }

        $handle = @fopen($zipPath, 'rb');
        $magic = $handle ? fread($handle, 4) : '';
        $handle && fclose($handle);

        $zip = new \ZipArchive();

        if (!is_string($magic) || !str_starts_with($magic, "PK\x03\x04") || $zip->open($zipPath) !== true) {
            return $this->fail('error_plugin_zip_invalid');
        }

        try {
            return $this->installZip($zip);
        } finally {
            $zip->close();
        }
    }

    private function installZip(\ZipArchive $zip): array
    {
        if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
            return $this->fail('error_plugin_zip_invalid');
        }

        // 1. every entry: safe name, not a symlink, allowed type, total size
        $files = []; // relative-to-archive name => index
        $total = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = is_array($stat) ? (string) $stat['name'] : '';

            if ($name === '' || str_starts_with($name, '__MACOSX/')) {
                continue;
            }

            $isDir = str_ends_with($name, '/');
            $clean = $this->safePath(rtrim($name, '/'));

            if ($clean === null) {
                return $this->fail('error_plugin_zip_unsafe', ['name' => mb_substr($name, 0, 80)]);
            }

            $opsys = 0;
            $attr = 0;

            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === \ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                return $this->fail('error_plugin_zip_unsafe', ['name' => mb_substr($name, 0, 80)]);
            }

            if ($isDir) {
                continue;
            }

            $base = basename($clean);

            if (in_array($base, self::SKIPPED, true)) {
                continue;
            }

            if (!$this->allowedFile($base)) {
                return $this->fail('error_plugin_zip_file_type', ['name' => mb_substr($clean, 0, 80)]);
            }

            $total += (int) $stat['size'];

            if ($total > self::MAX_UNPACKED) {
                return $this->fail('error_plugin_zip_too_big');
            }

            $files[$clean] = $i;
        }

        // 2. where is plugin.json: in the root, or in the single top-level folder
        $prefix = '';

        if (!isset($files[ManifestReader::FILE])) {
            $tops = array_unique(array_map(fn (string $n): string => explode('/', $n)[0], array_keys($files)));

            if (count($tops) !== 1 || !isset($files[$tops[0] . '/' . ManifestReader::FILE])) {
                return $this->fail('error_plugin_manifest_missing');
            }

            $prefix = $tops[0] . '/';
        }

        $read = ManifestReader::parse((string) $zip->getFromIndex($files[$prefix . ManifestReader::FILE]));

        if ($read['manifest'] === null) {
            return $this->fail($read['error'], $read['params']);
        }

        $manifest = $read['manifest'];
        $slug = $manifest['slug'];

        if (!isset($files[$prefix . ManifestReader::ENTRY])) {
            return $this->fail('error_plugin_entry_missing');
        }

        if (!PluginCatalog::isCompatible($manifest)) {
            return $this->fail('error_plugin_incompatible', ['required' => $manifest['requires_core'], 'current' => CoreVersion::current()]);
        }

        // 3. new plugin, or an update (only to a higher version)
        $existing = $this->catalog->find($slug);
        $updated = false;

        if ($existing !== null) {
            $installed = $existing['manifest']['version'] ?? '0.0.0';

            if (version_compare($manifest['version'], $installed, '<=')) {
                return $this->fail('error_plugin_not_newer', ['version' => $installed]);
            }

            // A paid plugin: only versions released while updates are included in the license.
            if ($manifest['paid'] && $this->licenses !== null && !$this->licenses->allowsVersionFrom($slug, $manifest['released_at'])) {
                return $this->fail('error_plugin_license_updates_ended', ['date' => (string) ($this->licenses->info($slug)['updates_until'] ?? '-')]);
            }

            $updated = true;
        }

        // 4. unpack into a temporary folder, then swap it in
        $work = rtrim($this->tmpDir, '/\\') . DIRECTORY_SEPARATOR . 'plugin-' . bin2hex(random_bytes(8));
        $staged = $work . DIRECTORY_SEPARATOR . $slug;

        if (!@mkdir($staged, 0775, true) && !is_dir($staged)) {
            return $this->fail('error_plugin_write_failed');
        }

        try {
            $written = 0;

            foreach ($files as $name => $index) {
                if ($prefix !== '' && !str_starts_with($name, $prefix)) {
                    continue; // outside the plugin folder: ignored
                }

                $relative = substr($name, strlen($prefix));
                $target = $staged . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);

                if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0775, true) && !is_dir(dirname($target))) {
                    return $this->fail('error_plugin_write_failed');
                }

                $in = $zip->getStream($zip->getNameIndex($index));
                $out = $in ? @fopen($target, 'wb') : false;

                if (!$in || !$out) {
                    return $this->fail('error_plugin_write_failed');
                }

                while (!feof($in)) {
                    $chunk = fread($in, 65536);
                    $written += strlen((string) $chunk);

                    if ($written > self::MAX_UNPACKED) { // the declared sizes may lie
                        fclose($in);
                        fclose($out);

                        return $this->fail('error_plugin_zip_too_big');
                    }

                    fwrite($out, (string) $chunk);
                }

                fclose($in);
                fclose($out);
            }

            return $this->swap($staged, $slug, $updated);
        } finally {
            $this->removeTree($work);
        }
    }

    private function swap(string $staged, string $slug, bool $updated): array
    {
        $target = $this->catalog->pluginsDir() . DIRECTORY_SEPARATOR . $slug;
        $backup = null;

        if ($updated) {
            $backup = $target . '.old-' . bin2hex(random_bytes(4));

            if (!@rename($target, $backup)) {
                return $this->fail('error_plugin_write_failed');
            }
        }

        if (!@rename($staged, $target)) {
            if ($backup !== null) {
                @rename($backup, $target); // put the old version back
            }

            return $this->fail('error_plugin_write_failed');
        }

        if ($backup !== null) {
            $this->removeTree($backup);
        }

        return ['ok' => true, 'slug' => $slug, 'updated' => $updated, 'error' => null, 'params' => []];
    }

    /** Relative path without tricks, or null. */
    private function safePath(string $path): ?string
    {
        if ($path === '' || strlen($path) > 200 || preg_match('/[\x00-\x1F\x7F\\\\]/', $path) || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path)) {
            return null;
        }

        $parts = explode('/', $path);

        if (count($parts) > self::MAX_DEPTH) {
            return null;
        }

        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return null;
            }
        }

        return $path;
    }

    private function allowedFile(string $base): bool
    {
        if (in_array($base, self::BARE_NAMES, true)) {
            return true;
        }

        if ($base[0] === '.') {
            return false; // .htaccess, .env, .user.ini ...
        }

        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));

        // double extensions such as shell.php.jpg are fine for the server here, but "x.phar"/"x.php5" are not in the list
        return in_array($ext, self::EXTENSIONS, true);
    }

    public function removeTree(string $dir): void
    {
        if (is_link($dir) || !is_dir($dir)) {
            is_file($dir) && @unlink($dir);

            return;
        }

        foreach (scandir($dir) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                $this->removeTree($dir . DIRECTORY_SEPARATOR . $item);
            }
        }

        @rmdir($dir);
    }

    private function fail(string $error, array $params = []): array
    {
        return ['ok' => false, 'slug' => null, 'updated' => false, 'error' => $error, 'params' => $params];
    }
}
