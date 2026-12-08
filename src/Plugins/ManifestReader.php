<?php

namespace App\Plugins;

/**
 * Reads and validates plugin.json — the passport of a plugin:
 *   slug (= folder name), name, version, requires_core, author, author_url, description, type, settings_url,
 *   and for paid plugins: paid (true), released_at (YYYY-MM-DD, the day this version was released) and optionally
 *   license_grace_days (1-365: days the plugin keeps working after its license term; without it the plugin never stops; see App\Licensing).
 * `name` and `description` are a string or an object per locale: {"uk": "...", "en": "..."}.
 */
final class ManifestReader
{
    public const TYPES = ['delivery', 'payment', 'other'];
    public const FILE = 'plugin.json';
    public const ENTRY = 'plugin.php';
    private const VERSION = '/^\d{1,4}\.\d{1,4}\.\d{1,4}(?:[-+][0-9A-Za-z.\-]{1,30})?$/';

    /**
     * @return array{manifest: ?array, error: ?string, params: array} error = translation key
     */
    public static function parse(string $json): array
    {
        $data = json_decode($json, true);

        if (!is_array($data) || array_is_list($data)) {
            return self::fail('error_plugin_manifest_invalid');
        }

        $slug = $data['slug'] ?? null;

        if (!is_string($slug) || !preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $slug)) {
            return self::fail('error_plugin_manifest_field', ['field' => 'slug']);
        }

        $name = self::text($data['name'] ?? null, 100);
        $description = self::text($data['description'] ?? '', 500, true);
        $version = $data['version'] ?? null;
        $requires = $data['requires_core'] ?? CoreVersion::current();
        $author = $data['author'] ?? '';
        $authorUrl = $data['author_url'] ?? '';
        $type = $data['type'] ?? 'other';
        $settingsUrl = $data['settings_url'] ?? '';
        $paid = $data['paid'] ?? false;
        $releasedAt = $data['released_at'] ?? '';
        $graceDays = $data['license_grace_days'] ?? null;

        $checks = [
            'name' => $name !== null,
            'description' => $description !== null,
            'version' => is_string($version) && preg_match(self::VERSION, $version) === 1,
            'requires_core' => is_string($requires) && preg_match(self::VERSION, $requires) === 1,
            'author' => is_string($author) && mb_strlen($author) <= 100 && !preg_match('/[\x00-\x1F\x7F]/', $author),
            'author_url' => $authorUrl === '' || (is_string($authorUrl) && self::isHttpsUrl($authorUrl)),
            'type' => is_string($type) && in_array($type, self::TYPES, true),
            'settings_url' => $settingsUrl === '' || (is_string($settingsUrl) && self::isAdminPath($settingsUrl)),
            'paid' => is_bool($paid),
            'license_grace_days' => $graceDays === null || ($paid === true && is_int($graceDays) && $graceDays >= 1 && $graceDays <= 365),
            'released_at' => $paid === true ? \App\Licensing\LicenseToken::isDate($releasedAt) : $releasedAt === '' || \App\Licensing\LicenseToken::isDate($releasedAt),
        ];

        foreach ($checks as $field => $ok) {
            if (!$ok) {
                return self::fail('error_plugin_manifest_field', ['field' => $field]);
            }
        }

        return [
            'manifest' => [
                'slug' => $slug, 'name' => $name, 'version' => $version, 'requires_core' => $requires, 'author' => $author,
                'author_url' => $authorUrl, 'description' => $description, 'type' => $type, 'settings_url' => $settingsUrl,
                'paid' => $paid === true, 'released_at' => (string) $releasedAt,
                'license_grace_days' => $graceDays,
            ],
            'error' => null,
            'params' => [],
        ];
    }

    /** @return array{manifest: ?array, error: ?string, params: array} */
    public static function readDir(string $dir): array
    {
        $file = $dir . DIRECTORY_SEPARATOR . self::FILE;

        if (!is_file($file) || filesize($file) > 65536) {
            return self::fail('error_plugin_manifest_missing');
        }

        $result = self::parse((string) file_get_contents($file));

        if ($result['manifest'] !== null && $result['manifest']['slug'] !== basename($dir)) {
            return self::fail('error_plugin_manifest_field', ['field' => 'slug']);
        }

        return $result;
    }

    /** A string, or the text of the wanted locale (then English, then the first one). */
    public static function localized(string|array $value, string $locale): string
    {
        if (is_string($value)) {
            return $value;
        }

        return (string) ($value[$locale] ?? $value['en'] ?? reset($value) ?: '');
    }

    /** @param string|array|null $value */
    private static function text(mixed $value, int $max, bool $allowEmpty = false): string|array|null
    {
        $valid = fn (mixed $s): bool => is_string($s) && mb_strlen($s) <= $max && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $s);

        if (is_string($value)) {
            return $valid($value) && ($allowEmpty || trim($value) !== '') ? $value : null;
        }

        if (is_array($value) && $value !== [] && !array_is_list($value)) {
            foreach ($value as $locale => $text) {
                if (!is_string($locale) || !preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/', $locale) || !$valid($text) || trim($text) === '') {
                    return null;
                }
            }

            return $value;
        }

        return null;
    }

    private static function isHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);

        return strlen($url) <= 255 && is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !empty($parts['host']) && !isset($parts['user']);
    }

    /** A page of this admin panel only ("/admin/..."): a plugin cannot send the administrator to another site. */
    private static function isAdminPath(string $path): bool
    {
        return strlen($path) <= 255 && !preg_match('#(?:^|/)\.+(?:/|$|\?|\#)#', $path) && preg_match('#^/admin(?:/[A-Za-z0-9._~\-]+)*/?(?:\?[A-Za-z0-9=&._~\-]*)?(?:\#[A-Za-z0-9_\-]*)?$#', $path) === 1;
    }

    private static function fail(string $key, array $params = []): array
    {
        return ['manifest' => null, 'error' => $key, 'params' => $params];
    }
}
