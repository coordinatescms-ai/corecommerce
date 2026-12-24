<?php

namespace App\Payment;

use App\Http\CsrfExemptions;
use App\Payment\Contracts\PaymentSettingsInterface;
use App\Plugins\PluginRuntime;
use App\Services\PaymentMethodService;
use App\Services\SettingsService;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\I18n\Translator;

/** Wires payments into the container. Called by the web entry point (register before the request is routed, boot after the plugins can be loaded). */
final class PaymentServiceProvider
{
    public static function register(Application $app): void
    {
        $c = $app->getContainer();

        $c->singleton(GatewayRegistry::class, fn () => new GatewayRegistry());
        $c->singleton(PaymentSettings::class, fn ($c) => new PaymentSettings($c->make(SettingsService::class)));
        $c->singleton(PaymentSettingsInterface::class, fn ($c) => $c->make(PaymentSettings::class));
        $c->singleton(GatewaySettingsService::class, fn ($c) => new GatewaySettingsService($c->make(GatewayRegistry::class), $c->make(SettingsService::class), $c->make(PaymentSettings::class)));
        $c->singleton(PaymentMethodService::class, fn ($c) => new PaymentMethodService($c->make(GatewayRegistry::class), $c->make(\App\Translation\TranslationForm::class)));
        $c->singleton(PaymentPlugins::class, fn ($c) => new PaymentPlugins($c->make(PluginRuntime::class), $c->make(GatewayRegistry::class), $c->make(PaymentSettings::class), $c->make(Translator::class)));

        // Gateways call the shop from outside (a webhook, the buyer coming back): no CSRF token possible. A notification is protected by the gateway's signature,
        // the return page changes nothing and is protected by its own signed address.
        CsrfExemptions::add('#^/payment/webhook/[a-z0-9_]{2,40}$#');
        CsrfExemptions::add('#^/payment/return/[0-9]{1,18}\.[a-f0-9]{32}$#');
    }

    /** Registers the gateways of the enabled payment plugins. */
    public static function boot(Application $app): void
    {
        try {
            $app->make(PaymentPlugins::class)->load();
        } catch (\Throwable $e) {
            error_log('Payment plugins were not loaded: ' . $e->getMessage());
        }
    }
}
