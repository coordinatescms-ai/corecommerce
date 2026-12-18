<?php

declare(strict_types=1);

namespace App\Import;

use App\Services\ProductImageProcessor;

/**
 * Downloads one photo for the import into a temporary file.
 *
 * Only https; the address must lead to a public server (the same rule as for the exchange-rate API: no private or reserved
 * addresses, so the shop cannot be used to reach the internal network); every redirect is checked again; the size and the time
 * are limited. The kind of file is NOT decided here: the photo processor looks into the content.
 */
class ImportImageDownloader
{
    public const MAX_REDIRECTS = 3;
    public const URL_MAX = 2000;

    /** @var (callable(string): array{path: ?string, error: ?string})|null */
    private $fetcher;

    /** @param (callable(string): array{path: ?string, error: ?string})|null $fetcher replaces the network (tests) */
    public function __construct(?callable $fetcher = null)
    {
        $this->fetcher = $fetcher;
    }

    /** @return ?string translation key of what is wrong with the address itself, null = acceptable */
    public static function checkUrl(string $url): ?string
    {
        if ($url === '' || strlen($url) > self::URL_MAX || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return 'import_image_url_invalid';
        }

        $parts = parse_url($url);

        if ($parts === false || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || !isset($parts['host']) || $parts['host'] === '' || isset($parts['user']) || isset($parts['pass'])) {
            return 'import_image_url_invalid';
        }

        $port = $parts['port'] ?? 443;

        return $port === 443 ? null : 'import_image_url_invalid';
    }

    /**
     * @return array{path: ?string, error: ?string} path = a temporary file (the caller deletes it); error = translation key
     */
    public function download(string $url): array
    {
        if ($this->fetcher !== null) {
            return ($this->fetcher)($url);
        }

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $invalid = self::checkUrl($url);

            if ($invalid !== null) {
                return ['path' => null, 'error' => $invalid];
            }

            $answer = $this->request($url);

            if ($answer['error'] !== null) {
                return ['path' => null, 'error' => $answer['error']];
            }

            if ($answer['location'] === null) {
                return ['path' => $answer['path'], 'error' => null];
            }

            $url = self::resolve($url, $answer['location']);
        }

        return ['path' => null, 'error' => 'import_image_download_failed'];
    }

    /** The target of a redirect as an absolute address. */
    public static function resolve(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $parts = parse_url($base);
        $origin = 'https://' . ($parts['host'] ?? '');

        if (str_starts_with($location, '//')) {
            return 'https:' . $location;
        }

        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $path = (string) ($parts['path'] ?? '/');

        return $origin . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }

    /**
     * @return array{path: ?string, error: ?string, location: ?string}
     */
    private function request(string $url): array
    {
        $fail = static fn (string $error): array => ['path' => null, 'error' => $error, 'location' => null];
        $parts = parse_url($url);
        $host = (string) $parts['host'];
        $ips = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) ? [trim($host, '[]')] : (gethostbynamel($host) ?: []);

        if ($ips === []) {
            return $fail('import_image_download_failed');
        }

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $fail('import_image_url_private');
            }
        }

        if (!function_exists('curl_init')) {
            return $fail('import_image_download_failed');
        }

        $file = tempnam(sys_get_temp_dir(), 'ccimg');

        if ($file === false) {
            return $fail('import_image_download_failed');
        }

        $out = fopen($file, 'wb');
        $received = 0;
        $location = null;
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: image/jpeg,image/png,image/webp,image/*;q=0.8'],
            CURLOPT_USERAGENT => 'CoreCommerce',
            CURLOPT_RESOLVE => [$host . ':443:' . $ips[0]],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location): int {
                if (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($out, &$received): int {
                $received += strlen($chunk);

                // one byte more than allowed is enough to know the file is too big; returning less stops the transfer
                return $received > ProductImageProcessor::MAX_BYTES ? 0 : (int) fwrite($out, $chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        fclose($out);

        if ($received > ProductImageProcessor::MAX_BYTES) {
            @unlink($file);

            return $fail('import_image_too_large');
        }

        if ($status >= 300 && $status < 400 && $location !== null && $location !== '') {
            @unlink($file);

            return ['path' => null, 'error' => null, 'location' => $location];
        }

        if ($ok === false || $status < 200 || $status >= 300) {
            @unlink($file);

            return $fail($status === 404 || $status === 410 ? 'import_image_not_found' : 'import_image_download_failed');
        }

        return ['path' => $file, 'error' => null, 'location' => null];
    }
}
