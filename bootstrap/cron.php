<?php

declare(strict_types=1);

/**
 * The one bootstrap of everything that runs from the command line: bin/console, cron_manager.php and scripts/cron/*.php.
 * Include it from the top level of a script: `$app = require dirname(__DIR__) . '/bootstrap/cron.php';`
 * It starts the application with the services the background work needs (database, settings, queue, carriers, plugins)
 * and applies the shop time zone. It is not for web requests.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/config.php';

\App\Logging\LogBootstrap::register(STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs');

use App\Cron\CronServiceProvider;
use App\Delivery\DeliveryServiceProvider;
use App\Services\LocalizationSettingsService;
use App\Services\SettingsService;
use CoreCommerce\Core\Application;

$app = Application::getInstance();
$app->bootstrap($config);
$app->instance(\CoreCommerce\Core\Container::class, $app->getContainer());
$app->singleton(SettingsService::class, fn() => new SettingsService());
$app->getContainer()->singleton(\App\Support\StoreInfo::class, fn($c) => new \App\Support\StoreInfo($c->make(SettingsService::class), (string) $app->getConfig('app.name')));

try {
    date_default_timezone_set((new LocalizationSettingsService(new SettingsService(), $app->make('locale'), (string) $app->getConfig('app.timezone')))->timezone());
} catch (\Throwable $e) {
    fwrite(STDERR, 'Time zone not applied: ' . $e->getMessage() . PHP_EOL);
}

DeliveryServiceProvider::register($app);
\App\Integration\IntegrationServiceProvider::register($app);
\App\Translation\TranslationServiceProvider::register($app);
// the photos of a CSV import are processed by cron with the "Media" settings of the shop
$app->getContainer()->singleton(\App\Services\MediaSettingsService::class, fn($c) => new \App\Services\MediaSettingsService($c->make(SettingsService::class), PUBLIC_PATH . DIRECTORY_SEPARATOR . 'uploads'));
CronServiceProvider::register($app);
\App\Mail\MailServiceProvider::register($app);
\App\Modules\ModuleLoader::register($app, MODULES_PATH);
DeliveryServiceProvider::boot($app);
\App\Payment\PaymentServiceProvider::register($app);
\App\Payment\PaymentServiceProvider::boot($app);
\App\Modules\ModuleLoader::boot($app);
\App\Integration\IntegrationServiceProvider::boot($app);

return $app;
