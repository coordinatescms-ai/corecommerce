<?php

namespace App\Mail;

use App\Services\MailSettingsService;
use App\Services\SettingsService;
use CoreCommerce\Core\Application;

/** Registers the mail transports. Used by the web entry point and bootstrap/cron.php; call it before ModuleLoader::register(). */
final class MailServiceProvider
{
    public static function register(Application $app): void
    {
        $c = $app->getContainer();
        $c->singleton(MailTransportRegistry::class, fn ($c) => new MailTransportRegistry(
            $c->make(SettingsService::class),
            new PhpMailerTransport($c->make(MailSettingsService::class))
        ));
    }
}
