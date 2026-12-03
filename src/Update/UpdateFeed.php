<?php

namespace App\Update;

use App\Plugins\CoreVersion;

/**
 * Reads and checks the description of releases: `updates.json` of the update server and `manifest.json` inside a
 * package. Everything is validated strictly and copied into a fixed shape; unknown fields are dropped. Nothing here is
 * trusted yet: the signature of a package is verified before it is installed (a later step).
 *
 * Release (normalized): version, released_at (Y-m-d|null), min_php, security (bool),
 * changelog (locale => list of lines), package (url,size,sha256,signature | null).
 */
final class UpdateFeed
{
    public const PRODUCT = 'corecommerce';
    public const MAX_RELEASES = 100;
    public const MAX_PACKAGE_BYTES = 209715200; // 200 MB
    private const CHANGELOG_LINES = 30;
    private const CHANGELOG_LINE_MAX = 300;

    /**
     * @return list<array<string,mixed>> releases of the stable channel, newest first
     * @throws \RuntimeException message = translation key
     */
    public static function parseFeed(string $json, string $serverUrl): array
    {
        $data = json_decode($json, true, 8);

        if (!is_array($data) || !is_array($data['releases'] ?? null) || !array_is_list($data['releases']) || count($data['releases']) > self::MAX_RELEASES) {
            throw new \RuntimeException('updates_error_feed_invalid');
        }

        if (($data['product'] ?? null) !== self::PRODUCT) {
            throw new \RuntimeException('updates_error_feed_product');
        }

        $releases = [];

        foreach ($data['releases'] as $item) {
            if (!is_array($item)) {
                throw new \RuntimeException('updates_error_feed_invalid');
            }

            if (($item['channel'] ?? 'stable') !== 'stable') {
                continue;
            }

            $release = self::release($item);

            if ($release === null) {
                throw new \RuntimeException('updates_error_feed_invalid');
            }

            $package = self::package($item['package'] ?? null, $serverUrl);

            if ($package === null) {
                throw new \RuntimeException('updates_error_feed_invalid');
            }

            $release['package'] = $package;
            $releases[$release['version']] = $release;
        }

        uksort($releases, fn (string $a, string $b): int => version_compare($b, $a));

        return array_values($releases);
    }

    /**
     * manifest.json of a package.
     *
     * @return array<string,mixed>|null null when it is not a valid manifest of this product
     */
    public static function parseManifest(string $json): ?array
    {
        $data = json_decode($json, true, 8);

        if (!is_array($data) || ($data['product'] ?? null) !== self::PRODUCT) {
            return null;
        }

        $release = self::release($data);

        return $release === null ? null : $release + ['package' => null];
    }

    /** @param array<string,mixed> $item @return array<string,mixed>|null */
    private static function release(array $item): ?array
    {
        $version = $item['version'] ?? null;

        if (!is_string($version) || !preg_match(CoreVersion::PATTERN, $version)) {
            return null;
        }

        $date = $item['released_at'] ?? null;
        $date = is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $date : null;
        $minPhp = $item['min_php'] ?? '8.1';

        if (!is_string($minPhp) || !preg_match('/^\d{1,2}\.\d{1,2}(\.\d{1,3})?$/', $minPhp)) {
            return null;
        }

        $changelog = [];

        foreach (is_array($item['changelog'] ?? null) ? $item['changelog'] : [] as $locale => $lines) {
            if (!is_string($locale) || !preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $locale) || !is_array($lines) || !array_is_list($lines)) {
                return null;
            }

            $clean = [];

            foreach (array_slice($lines, 0, self::CHANGELOG_LINES) as $line) {
                if (!is_string($line)) {
                    return null;
                }

                $line = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $line) ?? '');

                if ($line !== '') {
                    $clean[] = mb_substr($line, 0, self::CHANGELOG_LINE_MAX);
                }
            }

            $changelog[$locale] = $clean;
        }

        return [
            'version' => $version,
            'released_at' => $date,
            'min_php' => $minPhp,
            'security' => ($item['security'] ?? false) === true,
            'changelog' => $changelog,
        ];
    }

    /** @return array{url:string,size:int,sha256:string,signature:string}|null */
    private static function package(mixed $package, string $serverUrl): ?array
    {
        if (!is_array($package) || !is_string($package['url'] ?? null)) {
            return null;
        }

        $size = $package['size'] ?? null;
        $hash = $package['sha256'] ?? null;
        $signature = $package['signature'] ?? null;

        if (!is_int($size) || $size < 1 || $size > self::MAX_PACKAGE_BYTES
            || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/', $hash)
            || !is_string($signature) || !preg_match('#^[A-Za-z0-9+/]{86}==$#', $signature)) {
            return null;
        }

        $url = $package['url'];

        // a link relative to the server address ("packages/x.zip") or a full one
        if (!preg_match('#^https?://#i', $url)) {
            if (!preg_match('#^[A-Za-z0-9._\-]+(/[A-Za-z0-9._\-]+)*$#', $url) || str_contains($url, '..')) {
                return null;
            }

            $url = $serverUrl . '/' . $url;
        }

        $url = UpdateSettings::normalizeUrl($url);

        return $url === null ? null : ['url' => $url, 'size' => $size, 'sha256' => $hash, 'signature' => $signature];
    }
}
