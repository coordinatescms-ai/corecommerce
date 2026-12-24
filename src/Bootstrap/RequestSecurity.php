<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Security\ClientIp;
use App\Security\CspPolicy;
use App\Security\SecurityGate;
use App\Security\TransportSecurity;
use App\Services\SecuritySettingsService;
use App\Support\StoreInfo;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Http\Session;

/** The protection every web request passes first: HTTPS redirect and security headers, the client address, the session cookie. */
final class RequestSecurity
{
    public static function apply(Application $app): void
    {
        // HTTPS redirect, HSTS and Content-Security-Policy from System → Security and SSL (config security.disabled = emergency switch).
        if (PHP_SAPI !== 'cli' && !$app->getConfig('security.disabled')) {
            self::applyGate($app);
        }

        ClientIp::configure((bool) $app->getConfig('security.trust_proxy'), (array) $app->getConfig('security.trusted_proxies'));
        Session::configure(self::transport($app)->isSecure());
    }

    public static function transport(Application $app): TransportSecurity
    {
        return new TransportSecurity($_SERVER, (bool) $app->getConfig('security.trust_proxy'));
    }

    private static function applyGate(Application $app): void
    {
        try {
            $gate = SecurityGate::decide(
                $app->make(SecuritySettingsService::class)->formValues(),
                self::transport($app),
                $app->make(StoreInfo::class)->getSiteUrl(),
                $app->make(CspPolicy::class)
            );

            if ($gate['redirect'] !== null) {
                http_response_code($gate['redirect'][0]);
                header('Location: ' . $gate['redirect'][1]);
                exit;
            }

            foreach ($gate['headers'] as $line) {
                header($line, true);
            }
        } catch (\Throwable $e) {
            error_log('Security headers not applied: ' . $e->getMessage());
        }
    }
}
