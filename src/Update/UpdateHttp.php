<?php

namespace App\Update;

/**
 * Reads files from the update server: the small list of versions (get) and a package (download). The address may be set by
 * the shop owner, so every request is limited the same way as the exchange-rate client: https only (http only to this
 * computer, for development), no redirects, public addresses only (the checked address is the one connected to), a short
 * connect timeout and a size limit.
 */
class UpdateHttp
{
    public const FEED_MAX_BYTES = 1048576;

    /** @throws \RuntimeException message = translation key */
    public function get(string $url, int $maxBytes = self::FEED_MAX_BYTES): string
    {
        return $this->request($url, $maxBytes, null, 15, 'application/json');
    }

    /**
     * Saves a package into $destination (a new file, removed again on any failure).
     *
     * @throws \RuntimeException message = translation key
     */
    public function download(string $url, string $destination, int $maxBytes): void
    {
        try {
            $this->request($url, $maxBytes, $destination, 300, 'application/zip, application/octet-stream');
        } catch (\RuntimeException $e) {
            @unlink($destination);

            throw $e;
        }
    }

    /** @return string the body (empty when it was written to $file) */
    private function request(string $url, int $maxBytes, ?string $file, int $timeout, string $accept): string
    {
        $url = UpdateSettings::normalizeUrl($url) ?? '';
        $parts = parse_url($url);

        if ($url === '' || !is_array($parts) || !isset($parts['host'], $parts['scheme'])) {
            throw new \RuntimeException('updates_error_server_url');
        }

        $https = $parts['scheme'] === 'https';
        $host = strtolower($parts['host']);
        $port = (int) ($parts['port'] ?? ($https ? 443 : 80));
        $ips = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) ? [trim($host, '[]')] : (gethostbynamel($host) ?: []);

        if ($ips === []) {
            throw new \RuntimeException('updates_error_unreachable');
        }

        foreach ($ips as $ip) {
            $allowed = $https
                ? filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
                : in_array($ip, ['127.0.0.1', '::1'], true);

            if (!$allowed) {
                throw new \RuntimeException('updates_error_server_url');
            }
        }

        if (!function_exists('curl_init')) {
            throw new \RuntimeException('updates_error_curl_missing');
        }

        $sink = null;

        if ($file !== null) {
            $sink = @fopen($file, 'xb');

            if ($sink === false) {
                throw new \RuntimeException('updates_error_storage');
            }
        }

        $body = '';
        $received = 0;
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $https ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: ' . $accept],
            CURLOPT_USERAGENT => 'CoreCommerce-Updater',
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ips[0]],
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body, &$received, $maxBytes, $sink): int {
                $received += strlen($chunk);

                if ($received > $maxBytes) {
                    return 0; // more than announced: stop
                }

                if ($sink !== null) {
                    return fwrite($sink, $chunk) === strlen($chunk) ? strlen($chunk) : 0;
                }

                $body .= $chunk;

                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($sink !== null) {
            fclose($sink);
        }

        if ($ok === false || $status < 200 || $status >= 300) {
            throw new \RuntimeException($status === 404 ? 'updates_error_not_found' : 'updates_error_unreachable');
        }

        return $body;
    }
}
