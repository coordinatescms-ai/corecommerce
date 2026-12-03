<?php

namespace App\Support;

use App\Delivery\IsoCountries;

/**
 * The country of a visitor as told by the CDN / reverse proxy in front of the shop (Cloudflare CF-IPCountry, CloudFront, a custom X-Country-Code).
 * Used when checkout does not ask for a country. Nothing is looked up and no IP address is processed: the header is the only source.
 * A client can forge such a header when it reaches PHP directly, so it is read only when the owner said that a proxy is in front (TRUST_PROXY=true).
 */
class CdnCountry
{
    private const HEADERS = ['HTTP_CF_IPCOUNTRY', 'HTTP_CLOUDFRONT_VIEWER_COUNTRY', 'HTTP_X_COUNTRY_CODE'];

    public function __construct(private bool $trustProxy)
    {
    }

    /** @param array<string,mixed>|null $server defaults to $_SERVER */
    public function country(?array $server = null): ?string
    {
        if (!$this->trustProxy) {
            return null;
        }

        $server ??= $_SERVER;

        foreach (self::HEADERS as $header) {
            $code = self::code($server[$header] ?? null);

            if ($code !== null) {
                return $code;
            }
        }

        return null;
    }

    /** "ua" / "UA\n" -> "UA"; anything else (including XX and T1, which CDNs send for "unknown") -> null. */
    public static function code(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $code = strtoupper(trim($value));

        return preg_match('/^[A-Z]{2}$/', $code) === 1 && IsoCountries::isValid($code) ? $code : null;
    }
}
