<?php

declare(strict_types=1);

namespace App\Services;

use CoreCommerce\Core\I18n\LocalePacks;

/**
 * Installs and removes a language pack (a ZIP with translation files) from the admin panel.
 *
 * Translation files are PHP files, and PHP files are code. So a pack is never trusted: every file is checked before
 * anything is written. A file is accepted only if it is a plain list of texts, that is, `return [ 'key' => 'text', ... ];`
 * built from literals only. Function calls, variables, `include`, `eval`, closing tags and everything else the PHP
 * tokenizer can see are refused. The archive itself is checked too: only known paths, no `..`, no symlinks, size limits.
 *
 * A pack may add or change only these files, for one language code:
 *   src/lang/<code>/messages.php, src/lang/<code>/locale.php,
 *   modules/<Module>/lang/<code>/messages.php (only for a module that is installed),
 *   src/Tax/data/regions.<code>.php
 * Languages that config.php lists (the bundled ones) can never be replaced or removed by a pack.
 */
final class LanguagePackInstaller
{
    public const MAX_UPLOAD = 5242880;      // the ZIP: 5 MB
    public const MAX_UNPACKED = 12582912;   // all files together: 12 MB
    public const MAX_FILE = 4194304;        // one file: 4 MB
    public const MAX_ENTRIES = 40;
    public const MAX_KEYS = 20000;
    public const MAX_TEXT = 20000;

    private const CODE = '[a-z]{2,3}(?:_[a-z]{2,4})?';
    private const NOTES = ['README.txt', 'README.md', 'LICENSE', 'LICENSE.txt', 'CHANGELOG.md', 'config-snippet.txt'];
    private const SKIPPED = ['.DS_Store', 'Thumbs.db'];

    /**
     * @param string[] $protected codes of the languages that belong to the core (config.php), never touched by a pack
     */
    public function __construct(private string $root, private array $protected, private string $tmpDir)
    {
        $this->root = rtrim($root, '/\\');
    }

    /**
     * @return array{ok: bool, code: ?string, name: ?string, updated: bool, error: ?string, params: array}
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
            return $this->fail('error_language_pack_zip_invalid');
        }

        try {
            return $this->installZip($zip);
        } finally {
            $zip->close();
        }
    }

    /**
     * The languages that were added as packs (not the ones of config.php): code => display settings.
     *
     * @return array<string,array<string,mixed>>
     */
    public function installed(): array
    {
        $found = LocalePacks::discover($this->root . '/src/lang');

        return array_diff_key($found, array_flip($this->protected));
    }

    /** @return array{ok: bool, error: ?string, params: array} */
    public function remove(string $code): array
    {
        if (preg_match('/^' . self::CODE . '$/', $code) !== 1 || in_array($code, $this->protected, true) || !isset($this->installed()[$code])) {
            return ['ok' => false, 'error' => 'error_language_pack_unknown', 'params' => []];
        }

        $files = [
            $this->root . "/src/lang/$code/messages.php",
            $this->root . "/src/lang/$code/locale.php",
            $this->root . "/src/Tax/data/regions.$code.php",
        ];

        foreach (glob($this->root . '/modules/*/lang/' . $code . '/messages.php') ?: [] as $moduleFile) {
            $files[] = $moduleFile;
        }

        foreach ($files as $file) {
            if (is_file($file) && !@unlink($file)) {
                return ['ok' => false, 'error' => 'error_language_pack_write', 'params' => []];
            }
        }

        // the folders are removed only when they are empty: nothing that is not part of the pack is ever deleted
        @rmdir($this->root . "/src/lang/$code");

        foreach (glob($this->root . '/modules/*/lang/' . $code) ?: [] as $dir) {
            @rmdir($dir);
        }

        return ['ok' => true, 'error' => null, 'params' => []];
    }

    private function installZip(\ZipArchive $zip): array
    {
        if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
            return $this->fail('error_language_pack_zip_invalid');
        }

        // 1. every entry: safe name, not a symlink, a known place
        $entries = []; // clean name => index
        $total = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = is_array($stat) ? (string) $stat['name'] : '';

            if ($name === '' || str_starts_with($name, '__MACOSX/')) {
                continue;
            }

            $clean = $this->safePath(rtrim($name, '/'));

            if ($clean === null) {
                return $this->fail('error_language_pack_unsafe', ['name' => mb_substr($name, 0, 80)]);
            }

            $opsys = 0;
            $attr = 0;

            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === \ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                return $this->fail('error_language_pack_unsafe', ['name' => mb_substr($name, 0, 80)]);
            }

            if (str_ends_with($name, '/') || in_array(basename($clean), self::SKIPPED, true)) {
                continue;
            }

            $total += (int) $stat['size'];

            if ((int) $stat['size'] > self::MAX_FILE || $total > self::MAX_UNPACKED) {
                return $this->fail('error_language_pack_too_big');
            }

            $entries[$clean] = $i;
        }

        // the files may lie in the root of the archive, or in one folder that holds src/ and modules/
        $prefix = '';
        $tops = array_values(array_unique(array_map(static fn (string $n): string => explode('/', $n)[0], array_keys($entries))));

        if (count($tops) === 1 && !in_array($tops[0], ['src', 'modules'], true) && !in_array($tops[0], self::NOTES, true)) {
            $prefix = $tops[0] . '/';
        }

        // 2. classify: which language, which file
        $plan = []; // relative target path => ['index' => int, 'kind' => string]
        $codes = [];

        foreach ($entries as $clean => $index) {
            $rel = $prefix !== '' && str_starts_with($clean, $prefix) ? substr($clean, strlen($prefix)) : $clean;

            if (in_array($rel, self::NOTES, true)) {
                continue;
            }

            $code = ''; $kind = '';

            if (preg_match('#^src/lang/(' . self::CODE . ')/(messages|locale)\.php$#', $rel, $m) === 1) {
                [$code, $kind] = [$m[1], $m[2]];
            } elseif (preg_match('#^src/Tax/data/regions\.(' . self::CODE . ')\.php$#', $rel, $m) === 1) {
                [$code, $kind] = [$m[1], 'regions'];
            } elseif (preg_match('#^modules/([A-Za-z][A-Za-z0-9_]*)/lang/(' . self::CODE . ')/messages\.php$#', $rel, $m) === 1) {
                if (!is_dir($this->root . '/modules/' . $m[1])) {
                    continue; // a pack made for a shop that has more modules: not an error
                }

                [$code, $kind] = [$m[2], 'messages'];
            } else {
                return $this->fail('error_language_pack_file', ['name' => mb_substr($rel, 0, 80)]);
            }

            $codes[$code] = true;
            $plan[$rel] = ['index' => $index, 'kind' => $kind];
        }

        if (count($codes) !== 1) {
            return $this->fail(count($codes) === 0 ? 'error_language_pack_empty' : 'error_language_pack_several');
        }

        $code = (string) array_key_first($codes);

        if (in_array($code, $this->protected, true)) {
            return $this->fail('error_language_pack_protected', ['code' => $code]);
        }

        if (!isset($plan["src/lang/$code/messages.php"])) {
            return $this->fail('error_language_pack_no_texts');
        }

        // 3. read and check every file before anything is written
        $contents = [];

        foreach ($plan as $rel => $item) {
            $data = $zip->getFromIndex($item['index'], self::MAX_FILE + 1);

            if (!is_string($data) || strlen($data) > self::MAX_FILE) {
                return $this->fail('error_language_pack_too_big');
            }

            $parsed = self::literalArray($data, $this->tmpDir);

            if ($parsed === null || !self::shapeOk($parsed, $item['kind'])) {
                return $this->fail('error_language_pack_file_invalid', ['name' => $rel]);
            }

            if ($item['kind'] !== 'locale' && self::hasScript($parsed)) {
                return $this->fail('error_language_pack_unsafe_text', ['name' => $rel]);
            }

            $contents[$rel] = $data;
        }

        // 4. write: every file under a temporary name first, then renamed; on a failure the old files are put back
        $existing = is_file($this->root . "/src/lang/$code/messages.php");
        $name = (string) (self::literalArray($contents["src/lang/$code/locale.php"] ?? '', $this->tmpDir)['native_name'] ?? strtoupper($code));

        return $this->place($contents, $code, $existing, $name);
    }

    /** @param array<string,string> $contents */
    private function place(array $contents, string $code, bool $existing, string $name): array
    {
        $done = [];     // target => previous content (or null if the file is new)
        $staged = [];

        try {
            foreach ($contents as $rel => $data) {
                $target = $this->root . '/' . $rel;
                $dir = dirname($target);

                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new \RuntimeException('mkdir');
                }

                $temp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
                $staged[] = $temp;

                if (file_put_contents($temp, $data) === false) {
                    throw new \RuntimeException('write');
                }
            }

            foreach ($contents as $rel => $data) {
                $target = $this->root . '/' . $rel;
                $previous = is_file($target) ? file_get_contents($target) : null;
                $temp = array_shift($staged);

                if (!@rename($temp, $target)) {
                    $staged[] = $temp;

                    throw new \RuntimeException('rename');
                }

                $done[$target] = $previous === false ? null : $previous;
            }
        } catch (\Throwable) {
            foreach ($done as $target => $previous) {
                $previous === null ? @unlink($target) : @file_put_contents($target, $previous);
            }

            foreach ($staged as $temp) {
                @unlink($temp);
            }

            return $this->fail('error_language_pack_write');
        }

        return ['ok' => true, 'code' => $code, 'name' => $name, 'updated' => $existing, 'error' => null, 'params' => []];
    }

    /**
     * Decodes a PHP file that is nothing but `return <literal array>;`. Returns null for anything else.
     *
     * @return array<mixed>|null
     */
    public static function literalArray(string $source, ?string $tmpDir = null): ?array
    {
        // an optional strict_types declaration right after the opening tag
        $source = preg_replace('/^<\?php\s+declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;/', '<?php ', $source, 1) ?? $source;

        try {
            $tokens = token_get_all($source, TOKEN_PARSE);
        } catch (\Throwable) {
            return null; // a syntax error: such a file would break every page of the language
        }

        $allowed = [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_RETURN, T_CONSTANT_ENCAPSED_STRING, T_DOUBLE_ARROW, T_LNUMBER];
        $opened = false;

        foreach ($tokens as $token) {
            if (is_string($token)) {
                if (!in_array($token, ['[', ']', ',', ';'], true)) {
                    return null;
                }

                continue;
            }

            if (!in_array($token[0], $allowed, true)) {
                return null;
            }

            if ($token[0] === T_OPEN_TAG) {
                if ($opened || !str_starts_with(strtolower($token[1]), '<?php')) {
                    return null;
                }

                $opened = true;
            }
        }

        if (!$opened) {
            return null;
        }

        // only literals are left, so evaluating the file cannot run anything
        try {
            $value = (static function (string $code, string $dir) {
                is_dir($dir) || @mkdir($dir, 0775, true);
                $file = tempnam($dir, 'cc_lp_');

                if ($file === false) {
                    return null;
                }

                try {
                    file_put_contents($file, $code);

                    return include $file;
                } finally {
                    @unlink($file);
                }
            })($source, $tmpDir !== null && $tmpDir !== '' ? $tmpDir : sys_get_temp_dir());
        } catch (\Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    /** @param array<mixed> $value */
    private static function shapeOk(array $value, string $kind): bool
    {
        if ($kind === 'locale') {
            return true; // LocalePacks reads only the keys it knows and checks every value
        }

        if ($kind === 'regions') {
            foreach ($value as $country => $regions) {
                if (!is_string($country) || preg_match('/^[A-Z]{2}$/', $country) !== 1 || !is_array($regions)) {
                    return false;
                }

                foreach ($regions as $key => $label) {
                    // PHP turns numeric keys such as '10' into integers, so the key is checked as text
                    if (preg_match('/^[A-Za-z0-9\-]{1,12}$/', (string) $key) !== 1 || !is_string($label) || strlen($label) > 300) {
                        return false;
                    }
                }
            }

            return $value !== [];
        }

        if ($value === [] || count($value) > self::MAX_KEYS) {
            return false;
        }

        foreach ($value as $key => $text) {
            if (!is_string($key) || preg_match('/^[A-Za-z0-9_.\-]{1,120}$/', $key) !== 1 || !is_string($text) || strlen($text) > self::MAX_TEXT) {
                return false;
            }
        }

        return true;
    }

    /** Texts are shown on the pages: a pack must not bring scripts. */
    private static function hasScript(array $value): bool
    {
        array_walk_recursive($value, static function ($text) use (&$found): void {
            if (is_string($text) && preg_match('/<\s*(script|iframe|object|embed|link|meta|style|base|form)\b|javascript\s*:|\bon[a-z]+\s*=/i', $text) === 1) {
                $found = true;
            }
        });

        return (bool) ($found ?? false);
    }

    private function safePath(string $path): ?string
    {
        if ($path === '' || strlen($path) > 200 || preg_match('/[\x00-\x1F\x7F\\\\]/', $path) || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path)) {
            return null;
        }

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return null;
            }
        }

        return $path;
    }

    private function fail(string $error, array $params = []): array
    {
        return ['ok' => false, 'code' => null, 'name' => null, 'updated' => false, 'error' => $error, 'params' => $params];
    }
}
