<?php

declare(strict_types=1);

namespace App\Licensing;

/**
 * One request to the license server: POST of a small JSON, answer a small JSON. https only (http only to this computer,
 * for development), no redirects, short timeouts, a size limit. Nothing but the key, the product and the domain is sent.
 */
class LicenseHttp
{
    public const MAX_RESPONSE = 8192;

    /**
     * @param array<string,string> $body
     * @return array<string,mixed>
     * @throws \RuntimeException message = translation key
     */
    public function post(string $url, array $body): array
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) ? ($parts['scheme'] ?? '') : '';
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);

        if ($host === '' || isset($parts['user']) || ($scheme !== 'https' && !($scheme === 'http' && $local))) {
            throw new \RuntimeException('license_error_server_url');
        }

        if (!function_exists('curl_init')) {
            throw new \RuntimeException('license_error_curl_missing');
        }

        $ch = curl_init($url);
        $received = '';

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_USERAGENT => 'CoreCommerce-License/1.0',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$received): int {
                $received .= $chunk;

                return strlen($received) > self::MAX_RESPONSE ? 0 : strlen($chunk);
            },
        ]);

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($ok === false) {
            throw new \RuntimeException('license_error_server_unreachable');
        }

        $data = json_decode($received, true, 4);

        if (!is_array($data) || ($status >= 500 && !isset($data['error']))) {
            throw new \RuntimeException('license_error_server_unreachable');
        }

        return $data;
    }
}
