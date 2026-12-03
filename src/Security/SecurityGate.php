<?php

namespace App\Security;

use App\Services\SecuritySettingsService;

/**
 * Applies the saved security settings to one request: an HTTPS redirect or the response headers.
 * Three protective headers are always sent (a controller may replace one with header(), e.g. Referrer-Policy: no-referrer on payment pages):
 * nosniff (the browser does not guess a file type), a Referrer-Policy that does not leak full addresses to other sites,
 * and X-Frame-Options (the site cannot be put into a frame of another site; the same rule as CSP frame-ancestors for older browsers).
 */
final class SecurityGate
{
    public const BASE_HEADERS = [
        'X-Content-Type-Options: nosniff',
        'Referrer-Policy: strict-origin-when-cross-origin',
        'X-Frame-Options: SAMEORIGIN',
    ];

    /**
     * @return array{redirect: ?array{0: int, 1: string}, headers: string[]}
     */
    public static function decide(array $settings, TransportSecurity $transport, ?string $siteUrl, CspPolicy $csp): array
    {
        $result = ['redirect' => null, 'headers' => []];

        if ($settings['https_redirect'] && ($url = $transport->redirectUrl($siteUrl)) !== null) {
            $result['redirect'] = [$transport->redirectStatus(), $url];

            return $result;
        }

        $result['headers'] = self::BASE_HEADERS;

        // HSTS is meaningful (and accepted by browsers) only over HTTPS, and must never be pinned to a development host.
        if ($settings['hsts'] && $transport->isSecure() && !$transport->isLocalHost()) {
            $value = 'max-age=' . (int) $settings['hsts_max_age'];
            $value .= $settings['hsts_subdomains'] ? '; includeSubDomains' : '';
            $value .= $settings['hsts_preload'] && $settings['hsts_subdomains'] && $settings['hsts_max_age'] >= SecuritySettingsService::PRELOAD_MIN_AGE ? '; preload' : '';
            $result['headers'][] = 'Strict-Transport-Security: ' . $value;
        }

        if ($settings['csp_mode'] === 'enforce') {
            $result['headers'][] = 'Content-Security-Policy: ' . $csp->build();
        } elseif ($settings['csp_mode'] === 'report_only') {
            $result['headers'][] = 'Content-Security-Policy-Report-Only: ' . $csp->build();
        }

        return $result;
    }
}
