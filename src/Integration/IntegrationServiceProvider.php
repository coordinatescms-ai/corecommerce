<?php

declare(strict_types=1);

namespace App\Integration;

use App\Accounting\AccountingDocumentFactory;
use App\Accounting\AccountingDriverRegistry;
use App\Accounting\AccountingRelay;
use App\Http\CsrfExemptions;
use App\Inventory\InventoryDriverRegistry;
use App\Inventory\InventoryInterface;
use App\Inventory\InventoryProviderInterface;
use App\Inventory\WarehouseInventory;
use App\Services\StockLocationService;
use App\Support\Queue\DatabaseQueue;
use App\Support\Queue\JobRegistry;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Hooks\HookService;

/**
 * Wires the integration points of the core: the stock driver (WMS / ERP adapters), incoming webhooks and the accounting driver.
 * Called by the web entry point AND by bootstrap/cron.php (the queue worker must know the same jobs as the web).
 *
 * Plugins add themselves in their register/boot code:
 *   $app->make(InventoryDriverRegistry::class)->register('acme-wms', fn () => new AcmeInventory($app->make(InventoryDriverRegistry::class)->local()));
 *   $app->make(WebhookReceiverRegistry::class)->register(new AcmeWebhook(...));
 *   $app->make(AccountingDriverRegistry::class)->register('acme-books', fn () => new AcmeBooks(...));
 * and the owner switches with INVENTORY_DRIVER / ACCOUNTING_DRIVER in .env (config 'inventory.driver', 'accounting.driver').
 */
final class IntegrationServiceProvider
{
    public static function register(Application $app): void
    {
        $c = $app->getContainer();

        $c->singleton(WarehouseInventory::class, fn () => new WarehouseInventory());
        $c->singleton(InventoryDriverRegistry::class, fn ($c) => new InventoryDriverRegistry(
            fn (): InventoryProviderInterface => $c->make(WarehouseInventory::class),
            fn (): ?string => (string) $app->getConfig('inventory.driver')
        ));
        $c->singleton(InventoryProviderInterface::class, fn ($c) => $c->make(InventoryDriverRegistry::class)->active());
        $c->singleton(InventoryInterface::class, fn ($c) => $c->make(InventoryProviderInterface::class));
        $c->singleton(StockLocationService::class, fn () => new StockLocationService());
        $c->singleton(InventorySyncService::class, fn ($c) => new InventorySyncService($c->make(InventoryProviderInterface::class), $c->make(StockLocationService::class)));
        $c->singleton(EventRelay::class, fn ($c) => new EventRelay($c->make(HookService::class), $c->make(DatabaseQueue::class)));

        $c->singleton(WebhookReceiverRegistry::class, fn () => new WebhookReceiverRegistry());
        // Outside systems call without a CSRF token: the receiver of the channel checks the signature (IntegrationWebhookController).
        CsrfExemptions::add('#^/integrations/webhook/[a-z0-9][a-z0-9_-]{1,39}$#');

        $c->singleton(AccountingDriverRegistry::class, fn () => new AccountingDriverRegistry(fn (): ?string => (string) $app->getConfig('accounting.driver')));
        $c->singleton(AccountingDocumentFactory::class, fn () => new AccountingDocumentFactory());
    }

    /** After the queue exists: the events of orders and refunds reach the accounting driver (nothing happens while the driver is "none"). */
    public static function boot(Application $app): void
    {
        $c = $app->getContainer();
        AccountingRelay::register(
            $c->make(AccountingDriverRegistry::class),
            $c->make(HookService::class),
            $c->make(DatabaseQueue::class),
            $c->make(JobRegistry::class)
        );
    }
}
