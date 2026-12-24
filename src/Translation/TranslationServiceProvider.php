<?php

declare(strict_types=1);

namespace App\Translation;

use App\Http\LocaleUrl;
use App\Services\LocalizationSettingsService;
use App\Support\LocalePolicy;
use CoreCommerce\Core\Application;

/**
 * Wires the translations of the catalogue into the container. It works in a web request and in the command line
 * (import, cron): the language rules are read from the shop settings in both.
 */
final class TranslationServiceProvider
{
    public static function register(Application $app): void
    {
        $c = $app->getContainer();
        $policy = null;
        $policyOf = static function () use ($app, $c, &$policy): LocalePolicy {
            return $policy ??= new LocalePolicy($c->make(LocalizationSettingsService::class), (string) $app->make('locale')->getDefaultLocale());
        };

        $c->singleton(ContentLocale::class, static fn () => new ContentLocale(
            static fn (): string => (string) $app->make('locale')->getLocale(),
            static fn (): string => $policyOf()->defaultLocale(),
            static fn (): bool => preg_match('#^/admin(/|$)#', (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH)) === 1
        ));
        $c->singleton(LocaleUrl::class, static fn () => new LocaleUrl($policyOf()->defaultLocale(), $policyOf()->choices(), $policyOf()->canChoose()));
        $c->singleton(TranslationRepository::class, static fn () => new TranslationRepository());
        $c->singleton(TranslationInput::class, static fn () => new TranslationInput());
        $c->singleton(TranslationForm::class, static fn ($c) => new TranslationForm($c->make(TranslationRepository::class), $c->make(TranslationInput::class), $policyOf(), $app->make('locale')));
        $c->singleton(TranslationSql::class, static fn ($c) => new TranslationSql($c->make(ContentLocale::class)));
        $c->singleton(CatalogTranslator::class, static fn ($c) => new CatalogTranslator($c->make(TranslationRepository::class), $c->make(ContentLocale::class)));
    }
}
