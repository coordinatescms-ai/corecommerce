<?php

namespace App\Services;

/**
 * Gets an exchange rate from a link entered by the administrator (JSON over HTTPS).
 * The link may contain {from} and {to}: they are replaced with the currency codes.
 * The value read from the response means "1 {from} = N {to}".
 *
 * The address is entered by a person, so the request is limited: HTTPS only, no redirects, public addresses only
 * (the checked address is the one that is connected to), a short timeout and a small response.
 */
class ExchangeRateClient
{
    public const MAX_BYTES = 1048576;
    public const URL_MAX = 500;

    /** @var callable|null fn(string $url): string, replaces the network (tests) */
    private $fetcher;

    public function __construct(?callable $fetcher = null)
    {
        $this->fetcher = $fetcher;
    }

    /** Link with the codes put in. Null when it is not an acceptable https link. */
    public static function buildUrl(string $template, string $from, string $to): ?string
    {
        $url = str_replace(['{from}', '{to}'], [rawurlencode($from), rawurlencode($to)], trim($template));

        if ($url === '' || strlen($url) > self::URL_MAX || preg_match('/[\s\x00-\x1F\x7F]/', $url)) {
            return null;
        }

        $parts = parse_url($url);

        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?$/', $parts['host']) ? $url : null;
    }

    /**
     * @return string the rate as a decimal string (> 0, up to 8 decimals), already inverted when asked
     * @throws \RuntimeException message = translation key
     */
    public function fetchRate(string $template, string $from, string $to, ?string $path, bool $invert): string
    {
        $url = self::buildUrl($template, $from, $to);

        if ($url === null) {
            throw new \RuntimeException('error_currency_url_invalid');
        }

        $body = $this->fetcher !== null ? ($this->fetcher)($url) : $this->download($url);
        $rate = self::extract($body, $path, $to);

        if ($rate === null) {
            throw new \RuntimeException('error_currency_api_format');
        }

        return $invert ? self::invert($rate) : $rate;
    }

    /**
     * Finds the rate in a JSON text. With $path ("0.rate", "rates.UAH") that value is read; without it the rate is
     * searched: rates.{TO}, then the keys rate / value / price / last / close (the first one found, 4 levels deep).
     */
    public static function extract(string $json, ?string $path, string $to): ?string
    {
        $data = json_decode($json, true, 16);

        if (!is_array($data)) {
            return null;
        }

        if ($path !== null && trim($path) !== '') {
            $node = $data;

            foreach (explode('.', trim($path)) as $segment) {
                if (!is_array($node) || !array_key_exists($segment, $node)) {
                    return null;
                }

                $node = $node[$segment];
            }

            return self::normalize($node);
        }

        $queue = [[$data, 0]];

        while ($queue !== []) {
            [$node, $depth] = array_shift($queue);

            if (isset($node['rates']) && is_array($node['rates'])) {
                foreach ($node['rates'] as $code => $value) {
                    if (strcasecmp((string) $code, $to) === 0 && ($rate = self::normalize($value)) !== null) {
                        return $rate;
                    }
                }
            }

            foreach (['rate', 'value', 'price', 'last', 'close'] as $key) {
                if (isset($node[$key]) && ($rate = self::normalize($node[$key])) !== null) {
                    return $rate;
                }
            }

            if ($depth < 4) {
                foreach ($node as $child) {
                    if (is_array($child)) {
                        $queue[] = [$child, $depth + 1];
                    }
                }
            }
        }

        return null;
    }

    /** A number (or numeric text, "41,5" too) -> "41.5"; null when it is not a positive number. */
    public static function normalize(mixed $value): ?string
    {
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }

        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            return null;
        }

        $number = (float) $value;

        if (!is_finite($number) || $number <= 0 || $number > 1e12) {
            return null;
        }

        $text = rtrim(rtrim(number_format($number, 8, '.', ''), '0'), '.');

        return $text === '' || $text === '0' ? null : $text;
    }

    /** 1 / rate with 8 decimals. */
    public static function invert(string $rate): string
    {
        $result = function_exists('bcdiv') ? bcdiv('1', $rate, 8) : number_format(1 / (float) $rate, 8, '.', '');
        $text = rtrim(rtrim($result, '0'), '.');

        return $text === '' ? '0' : $text;
    }

    /** @throws \RuntimeException message = translation key */
    private function download(string $url): string
    {
        $parts = parse_url($url);
        $host = (string) $parts['host'];
        $port = (int) ($parts['port'] ?? 443);
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);

        if ($ips === []) {
            throw new \RuntimeException('error_currency_api_failed');
        }

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \RuntimeException('error_currency_url_invalid');
            }
        }

        if (!function_exists('curl_init')) {
            throw new \RuntimeException('error_currency_api_failed');
        }

        $body = '';
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'CoreCommerce',
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ips[0]],
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body): int {
                $body .= $chunk;

                return strlen($body) > self::MAX_BYTES ? 0 : strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($ok === false || $status < 200 || $status >= 300) {
            throw new \RuntimeException('error_currency_api_failed');
        }

        return $body;
    }
}
