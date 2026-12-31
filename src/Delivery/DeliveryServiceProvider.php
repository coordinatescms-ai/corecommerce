<?php

namespace App\Delivery;

use App\Delivery\Jobs\CreateWaybillJob;
use App\Services\CarrierSettingsService;
use App\Services\DeliveryMethodService;
use App\Services\DeliverySettingsService;
use App\Services\SettingsService;
use App\Support\Cache\CacheFactory;
use App\Support\Cache\CacheInterface;
use App\Support\Queue\DatabaseQueue;
use App\Support\Queue\JobRegistry;
use App\Support\Queue\Worker;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Hooks\HookService;
use CoreCommerce\Core\I18n\Translator;
use App\Plugins\PluginCatalog;
use App\Plugins\PluginInstaller;
use App\Plugins\PluginRepository;
use App\Plugins\PluginRuntime;
use App\Plugins\PluginService;
use CoreCommerce\Core\Plugin\PluginManager;

/**
 * Wires delivery, cache and queue into the container. Used by the web entry point and by bin/console,
 * so both see exactly the same services.
 */
final class DeliveryServiceProvider
{
    public static function register(Application $app): void
    {
        $c = $app->getContainer();

        $c->singleton(CacheInterface::class, fn () => CacheFactory::make((array) $app->getConfig('cache'), (array) $app->getConfig('redis')));
        $c->singleton(DatabaseQueue::class, fn () => new DatabaseQueue());
        $c->singleton(JobRegistry::class, function ($c) {
            $registry = new JobRegistry();
            $registry->register(ShipmentService::JOB, fn () => new CreateWaybillJob($c->make(CarrierRegistry::class)));
            $registry->register(\App\PriceBulk\PriceBulkService::JOB_APPLY, fn () => new \App\PriceBulk\PriceBulkJob($c->make(\App\PriceBulk\PriceBulkService::class), $c->make(DatabaseQueue::class), false));
            $registry->register(\App\PriceBulk\PriceBulkService::JOB_ROLLBACK, fn () => new \App\PriceBulk\PriceBulkJob($c->make(\App\PriceBulk\PriceBulkService::class), $c->make(DatabaseQueue::class), true));
            $registry->register(\App\Import\ImportPhotoQueue::TYPE, fn () => new \App\Import\ImportPhotoJob($c->make(\App\Import\ProductImportService::class), $c->make(\App\Import\ImportPhotoQueue::class)));

            return $registry;
        });
        $c->singleton(Worker::class, fn ($c) => new Worker($c->make(DatabaseQueue::class), $c->make(JobRegistry::class)));

        $c->singleton(CarrierRegistry::class, fn () => new CarrierRegistry());
        $c->singleton(CarrierSettings::class, fn ($c) => new CarrierSettings($c->make(SettingsService::class)));
        $c->singleton(PluginManager::class, fn ($c) => new PluginManager(PLUGINS_PATH, $c->make(HookService::class)));
        $c->singleton(PluginRepository::class, fn () => new PluginRepository());
        $c->singleton(PluginCatalog::class, fn ($c) => new PluginCatalog(PLUGINS_PATH, $c->make(PluginRepository::class)));
        $c->singleton(\App\Licensing\LicenseService::class, function ($c) {
            $app = \CoreCommerce\Core\Application::getInstance();
            $server = $app->getConfig('licenses.server_url');

            return new \App\Licensing\LicenseService(
                $c->make(SettingsService::class),
                new \App\Licensing\LicenseKeys(),
                new \App\Licensing\LicenseHttp(),
                \App\Licensing\LicenseService::domainOf((string) $app->getConfig('app.url')),
                is_string($server) && $server !== '' ? $server : \App\Licensing\LicenseService::DEFAULT_SERVER
            );
        });
        $c->singleton(PluginRuntime::class, fn ($c) => new PluginRuntime($c->make(PluginCatalog::class), $c->make(PluginRepository::class), $c->make(PluginManager::class), $c->make(\App\Licensing\LicenseService::class)));
        $c->singleton(PluginInstaller::class, fn ($c) => new PluginInstaller($c->make(PluginCatalog::class), STORAGE_PATH . DIRECTORY_SEPARATOR . 'tmp', $c->make(\App\Licensing\LicenseService::class)));
        $c->singleton(PluginService::class, fn ($c) => new PluginService(
            $c->make(PluginCatalog::class),
            $c->make(PluginRepository::class),
            $c->make(PluginRuntime::class),
            $c->make(PluginInstaller::class),
            $c->make(CarrierRegistry::class),
            $c->make(CarrierSettings::class),
            $c->make(\App\Payment\GatewayRegistry::class),
            $c->make(\App\Payment\PaymentSettings::class),
            $c->make(\App\Licensing\LicenseService::class)
        ));
        $c->singleton(DeliveryPlugins::class, fn ($c) => new DeliveryPlugins(
            $c->make(PluginRuntime::class),
            $c->make(CarrierRegistry::class),
            $c->make(CarrierSettings::class),
            $c->make(Translator::class)
        ));

        $c->singleton(DeliverySettingsService::class, fn ($c) => new DeliverySettingsService($c->make(SettingsService::class)));
        $c->singleton(CarrierSettingsService::class, fn ($c) => new CarrierSettingsService($c->make(CarrierRegistry::class), $c->make(SettingsService::class), $c->make(DeliveryMethodService::class)));
        $c->singleton(DeliveryMethodService::class, fn ($c) => new DeliveryMethodService($c->make(CarrierRegistry::class), $c->make(\App\Services\CurrencyService::class), $c->make(\App\Translation\TranslationForm::class)));
        $c->singleton(DirectoryService::class, fn ($c) => new DirectoryService($c->make(CarrierRegistry::class), $c->make(CacheInterface::class)));
        $c->singleton(QuoteService::class, fn ($c) => new QuoteService($c->make(CarrierRegistry::class), $c->make(CacheInterface::class)));
        $c->singleton(ShipmentService::class, fn ($c) => new ShipmentService(
            $c->make(CarrierRegistry::class),
            $c->make(DeliveryMethodService::class),
            $c->make(DeliverySettingsService::class),
            $c->make(QuoteService::class),
            $c->make(DatabaseQueue::class)
        ));
    }

    /** Registers built-in and plugin carriers. Called once per request, after the bindings above. */
    public static function boot(Application $app): void
    {
        try {
            $app->make(DeliveryPlugins::class)->load();
        } catch (\Throwable $e) {
            error_log('Delivery plugins were not loaded: ' . $e->getMessage());
        }
    }
}
