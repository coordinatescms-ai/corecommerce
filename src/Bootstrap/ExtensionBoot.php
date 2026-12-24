<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Delivery\DeliveryServiceProvider;
use App\Integration\IntegrationServiceProvider;
use App\Modules\ModuleLoader;
use App\Payment\PaymentServiceProvider;
use App\Services\RememberTokenService;
use App\Services\UserService;
use App\Support\Queue\DatabaseQueue;
use App\Support\Queue\Worker;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Security\Auth;

/** Starts the carriers, payment plugins, modules and integrations, and what depends on them. Modules add their routes here. */
final class ExtensionBoot
{
    public static function boot(Application $app): void
    {
        DeliveryServiceProvider::boot($app);
        PaymentServiceProvider::boot($app);
        ModuleLoader::boot($app);
        IntegrationServiceProvider::boot($app);

        self::runSyncQueueAfterResponse($app);

        // Roles and existence of the logged-in user are re-read from the database once per request,
        // so a role change or a deleted account takes effect immediately.
        Auth::setUserResolver(static fn (int $id) => $app->make(UserService::class)->findSessionUser($id));
        Auth::setRememberStore($app->make(RememberTokenService::class));
    }

    /**
     * QUEUE_DRIVER=sync: background jobs added during this request (a waybill) are run right after the response is sent.
     * Any other driver: a worker runs them (php bin/console queue:work, cron every minute).
     */
    private static function runSyncQueueAfterResponse(Application $app): void
    {
        if ((string) $app->getConfig('queue.driver') !== 'sync') {
            return;
        }

        register_shutdown_function(static function () use ($app): void {
            if (!$app->make(DatabaseQueue::class)->pushedInThisRequest()) {
                return;
            }

            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            try {
                $app->make(Worker::class)->work(5);
            } catch (\Throwable $e) {
                error_log('Queue worker failed: ' . $e->getMessage());
            }
        });
    }
}
