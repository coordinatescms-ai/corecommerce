<?php

namespace App\Themes;

/** Installs presentation-only theme archives; PHP, server config, and traversal entries are never extracted. */
final class ThemeInstaller
{
    public const MAX_UPLOAD = 20971520;
    private const MAX_ENTRIES = 3000;
    private const MAX_UNPACKED = 52428800;
    private const MAX_DEPTH = 12;
    private const EXTENSIONS = ['json', 'twig', 'css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'md', 'txt', 'woff', 'woff2', 'ttf'];
    private const BARE_NAMES = ['LICENSE', 'README', 'CHANGELOG', 'NOTICE'];

    public function __construct(private ThemeCatalog $catalog)
    {
    }

    public function install(string $zipPath): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return $this->fail('error_theme_zip_unavailable');
        }

        $handle = @fopen($zipPath, 'rb');
        $magic = $handle ? fread($handle, 4) : '';
        $handle && fclose($handle);
        $zip = new \ZipArchive();

        if (!is_string($magic) || !str_starts_with($magic, "PK\x03\x04") || $zip->open($zipPath) !== true) {
            return $this->fail('error_theme_zip_invalid');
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
            return $this->fail('error_theme_zip_invalid');
        }

        $files = [];
        $normalizedNames = [];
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
                return $this->fail('error_theme_zip_unsafe', ['name' => mb_substr($name, 0, 80)]);
            }

            $normalizedName = mb_strtolower($clean, 'UTF-8');

            if (isset($normalizedNames[$normalizedName])) {
                return $this->fail('error_theme_zip_invalid');
            }

            $normalizedNames[$normalizedName] = true;

            $opsys = 0;
            $attr = 0;

            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === \ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                return $this->fail('error_theme_zip_unsafe', ['name' => mb_substr($name, 0, 80)]);
            }

            if ($isDir) {
                continue;
            }

            $base = basename($clean);

            if (!in_array($base, self::BARE_NAMES, true) && ($base[0] === '.' || !in_array(strtolower(pathinfo($base, PATHINFO_EXTENSION)), self::EXTENSIONS, true))) {
                return $this->fail('error_theme_zip_file_type', ['name' => mb_substr($clean, 0, 80)]);
            }

            $total += (int) ($stat['size'] ?? 0);

            if ($total > self::MAX_UNPACKED) {
                return $this->fail('error_theme_zip_too_big');
            }

            $files[$clean] = $i;
        }

        // Theme archives must contain a single root directory; this keeps the theme slug unambiguous.
        $tops = array_unique(array_map(static fn (string $name): string => explode('/', $name)[0], array_keys($files)));

        if (count($tops) !== 1) {
            return $this->fail('error_theme_manifest_missing');
        }

        $slug = (string) reset($tops);

        if (!preg_match(ThemeCatalog::SLUG_PATTERN, $slug) || !isset($files[$slug . '/theme.json'])) {
            return $this->fail('error_theme_manifest_missing');
        }

        $manifestJson = $zip->getFromIndex($files[$slug . '/theme.json']);
        $manifest = is_string($manifestJson) && strlen($manifestJson) <= 65536 ? json_decode($manifestJson, true) : null;

        if (!is_array($manifest) || $this->catalog->validateManifest($manifest, $slug) === null) {
            return $this->fail('error_theme_manifest_invalid');
        }

        if (!isset($files[$slug . '/views/layout.twig'])) {
            return $this->fail('error_theme_layout_missing');
        }

        if ($this->catalog->find($slug) !== null || file_exists($this->catalog->themesDir() . DIRECTORY_SEPARATOR . $slug)) {
            return $this->fail('error_theme_exists');
        }

        // A parent must already be installed; otherwise the saved inheritance chain would be broken.
        $parent = $manifest['parent'] ?? null;

        if ($parent !== null && $this->catalog->find($parent) === null) {
            return $this->fail('error_theme_parent');
        }

        $themesDir = $this->catalog->themesDir();
        $work = $themesDir . DIRECTORY_SEPARATOR . '.install-' . bin2hex(random_bytes(8));
        $stage = $work . DIRECTORY_SEPARATOR . $slug;

        if (!@mkdir($stage, 0750, true) && !is_dir($stage)) {
            return $this->fail('error_theme_write_failed');
        }

        try {
            $written = 0;

            foreach ($files as $name => $index) {
                if (!str_starts_with($name, $slug . '/')) {
                    continue;
                }

                $relative = substr($name, strlen($slug) + 1);
                $target = $stage . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);

                if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0750, true) && !is_dir(dirname($target))) {
                    return $this->fail('error_theme_write_failed');
                }

                $in = $zip->getStream($zip->getNameIndex($index));
                $out = $in ? @fopen($target, 'wb') : false;

                if (!$in || !$out) {
                    if (is_resource($in)) {
                        fclose($in);
                    }

                    return $this->fail('error_theme_write_failed');
                }

                while (!feof($in)) {
                    $chunk = fread($in, 65536);
                    $written += strlen((string) $chunk);

                    if ($written > self::MAX_UNPACKED || fwrite($out, (string) $chunk) !== strlen((string) $chunk)) {
                        fclose($in);
                        fclose($out);

                        return $this->fail('error_theme_zip_too_big');
                    }
                }

                fclose($in);
                fclose($out);
                @chmod($target, 0640);
            }

            if (!@rename($stage, $themesDir . DIRECTORY_SEPARATOR . $slug)) {
                return $this->fail('error_theme_write_failed');
            }

            return ['ok' => true, 'slug' => $slug, 'error' => null];
        } finally {
            $this->removeTree($work);
        }
    }

    private function safePath(string $path): ?string
    {
        if ($path === '' || strlen($path) > 200 || !mb_check_encoding($path, 'UTF-8') || preg_match('/[\x00-\x1F\x7F\\\\<>:"|?*]/', $path) || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path)) {
            return null;
        }

        $parts = explode('/', $path);

        if (count($parts) > self::MAX_DEPTH) {
            return null;
        }

        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..' || preg_match('/[. ]$/u', $part) || preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/i', $part)) {
                return null;
            }
        }

        return $path;
    }

    private function removeTree(string $path): void
    {
        if (is_link($path)) {
            @unlink($path);
            @rmdir($path);

            return;
        }

        if (!is_dir($path)) {
            is_file($path) && @unlink($path);

            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path . DIRECTORY_SEPARATOR . $entry);
            }
        }

        @rmdir($path);
    }

    private function fail(string $error, array $params = []): array
    {
        return ['ok' => false, 'slug' => null, 'error' => $error, 'params' => $params];
    }
}
