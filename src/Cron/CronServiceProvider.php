<?php

namespace App\Cron;

use App\Cart\CartRepository;
use App\Cron\Tasks\CartPruneTask;
use App\Cron\Tasks\DeliverySyncTask;
use App\Cron\Tasks\DeliveryTrackTask;
use App\Cron\Tasks\QueueWorkTask;
use App\Cron\Tasks\SitemapTask;
use App\Seo\Sitemap\SitemapService;
use App\Delivery\DirectoryService;
use App\Delivery\TrackingService;
use App\Support\Queue\Worker;
use CoreCommerce\Core\Application;

/**
 * Registers the cron services and the core tasks. Used by the web entry point, bootstrap/cron.php and bin/console,
 * so all of them see the same tasks. Call it before DeliveryServiceProvider::boot(): plugins add their tasks while they boot.
 */
final class CronServiceProvider
{
    public static function register(Application $app): void
    {
        $c = $app->getContainer();
        $c->singleton(SitemapService::class, fn ($c) => new SitemapService($c->make(\App\Services\SettingsService::class), $c->make(\App\Support\StoreInfo::class), PUBLIC_PATH, $c->make(\App\Http\LocaleUrl::class)));

        $c->singleton(CronRegistry::class, function ($c) {
            $registry = new CronRegistry();
            $registry->register(new QueueWorkTask(fn () => $c->make(Worker::class)));
            $registry->register(new DeliveryTrackTask(fn () => $c->make(TrackingService::class)));
            $registry->register(new DeliverySyncTask(fn () => $c->make(DirectoryService::class)));
            $registry->register(new CartPruneTask(fn () => $c->make(CartRepository::class)));

            $registry->register(new SitemapTask(fn () => $c->make(SitemapService::class)));
            $registry->register(new \App\Cron\Tasks\UpdateCheckTask(fn () => $c->make(\App\Update\UpdateChecker::class)));
            $registry->register(new \App\Cron\Tasks\CancelUnpaidOrdersTask(fn () => $c->make(\App\Payment\AbandonedOrderService::class)));

            return $registry;
        });
    }
}
