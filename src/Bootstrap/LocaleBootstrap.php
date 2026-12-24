<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Http\LocaleRouting;
use App\Http\LocaleUrl;
use App\Services\LocalizationSettingsService;
use App\Support\LocalePolicy;
use App\Support\StoreInfo;
use CoreCommerce\Core\Application;

/** The time zone and the interface language of the request. Runs before routes are matched: it takes /de/... off the address. */
final class LocaleBootstrap
{
    public static function apply(Application $app): void
    {
        // Time zone chosen in Settings → General → Localization (falls back to the configured one when the database is unavailable).
        try {
            date_default_timezone_set($app->make(LocalizationSettingsService::class)->timezone());
        } catch (\Throwable $e) {
            error_log($e->getMessage());
        }

        $locale = $app->make('locale');
        $policy = $app->make(LocalePolicy::class);

        // Language addresses (/de/...): the code is read and removed from the address before anything looks at the path.
        $routing = new LocaleRouting($app->make(LocaleUrl::class));
        $addressLocale = $routing->enter();

        // Priority: the language in the address; the language set by the administrator; then the visitor's own choice (cookie,
        // see LocaleController) unless the administrator reserved the choice; the admin panel uses the signed-in person's choice.
        $cookie = $_COOKIE['locale'] ?? null;
        $resolved = $addressLocale
            ?? $policy->resolve(is_string($cookie) ? $cookie : null, self::isAdminArea(), $locale->getSupportedLocales());

        if ($locale->isSupported($resolved)) {
            $locale->setLocale($resolved);
            $app->make('translator')->setLocale($resolved);
        }

        $routing->prepare(
            $addressLocale,
            $locale->getLocale(),
            rtrim($app->make(StoreInfo::class)->absoluteUrl('/'), '/'),
            RequestSecurity::transport($app)->isSecure()
        );
    }

    public static function isAdminArea(): bool
    {
        return (bool) preg_match('#^/admin(/|$)#', (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
    }
}
