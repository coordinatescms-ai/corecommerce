<?php

declare(strict_types=1);

namespace Modules\Mailer;

use App\Admin\AdminMenu;
use App\Mail\MailTransportRegistry;
use App\Modules\ModuleInterface;
use App\Modules\ModuleLoader;
use App\Services\SettingsService;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\RouteLoader;

/** The Mailer module: adds the "mailer" transport (drivers smtp and log), its admin page and menu item. The core knows nothing about it. */
final class MailerModule implements ModuleInterface
{
    public function register(Application $app): void
    {
        $c = $app->getContainer();
        $dir = dirname(__DIR__);

        $c->singleton(MailerSettings::class, fn ($c) => new MailerSettings($c->make(SettingsService::class), $c->make(\App\Services\MailSettingsService::class)));
        $app->make(MailTransportRegistry::class)->register(MailerSettings::TRANSPORT, fn () => new MailerTransport(
            $c->make(MailerSettings::class),
            $c->make(MailTransportRegistry::class)->get(MailTransportRegistry::BUILTIN),
            $c->make(\App\Services\MailSettingsService::class),
            $c->make(MailQueue::class),
            $c->make(\Modules\Mailer\Api\ApiTransport::class),
            $c->make(MailTemplates::class)
        ));
        $c->singleton(MailTemplates::class, fn () => new MailTemplates());
        $c->singleton(\Modules\Mailer\Api\ApiTransport::class, fn ($c) => new \Modules\Mailer\Api\ApiTransport($c->make(MailerSettings::class), $c->make(\App\Services\MailSettingsService::class)));
        $c->singleton(MailQueue::class, fn ($c) => new MailQueue($c->make(\App\Support\Queue\DatabaseQueue::class)));
        $app->make(\App\Support\Queue\JobRegistry::class)->register(MailQueue::JOB, fn () => new SendMailJob(
            $c->make(MailQueue::class),
            $c->make(MailTransportRegistry::class)->get(MailerSettings::TRANSPORT)
        ));
        $c->singleton(OrderMails::class, fn ($c) => new OrderMails($c->make(MailerSettings::class), $c->make(\App\Support\Queue\DatabaseQueue::class)));
        $app->make(\App\Support\Queue\JobRegistry::class)->register(OrderMails::JOB, fn () => $c->make(OrderMails::class));
        $c->make(OrderMails::class)->listen($c->make(\CoreCommerce\Core\Hooks\HookService::class));
        $c->singleton(Marketing\Subscribers::class, fn () => new Marketing\Subscribers());
        $c->singleton(Marketing\MarketingSettings::class, fn ($c) => new Marketing\MarketingSettings($c->make(SettingsService::class)));
        $c->singleton(Marketing\Turnstile::class, fn ($c) => new Marketing\Turnstile($c->make(SettingsService::class)));
        $c->singleton(Marketing\FormGuard::class, fn () => new Marketing\FormGuard((string) $app->getConfig('app.key')));
        $c->singleton(Marketing\SubscriptionJob::class, fn ($c) => new Marketing\SubscriptionJob($c->make(Marketing\Subscribers::class), $c->make(Marketing\MarketingSettings::class), $c->make(\App\Support\Queue\DatabaseQueue::class)));
        $app->make(\App\Support\Queue\JobRegistry::class)->register(Marketing\SubscriptionJob::JOB, fn () => $c->make(Marketing\SubscriptionJob::class));
        $c->singleton(Marketing\BackgroundWork::class, fn ($c) => new Marketing\BackgroundWork($c->make(\App\Cron\CronTaskService::class)));
        $c->singleton(Marketing\Campaigns::class, fn () => new Marketing\Campaigns());
        $c->singleton(Marketing\CampaignJob::class, fn ($c) => new Marketing\CampaignJob($c->make(Marketing\Campaigns::class), $c->make(Marketing\MarketingSettings::class), $c->make(\App\Support\Queue\DatabaseQueue::class)));
        $app->make(\App\Support\Queue\JobRegistry::class)->register(Marketing\CampaignJob::JOB, fn () => $c->make(Marketing\CampaignJob::class));
        $c->singleton(Marketing\MarketingEvents::class, fn ($c) => new Marketing\MarketingEvents($c->make(Marketing\MarketingSettings::class), $c->make(\App\Support\Queue\DatabaseQueue::class), $c->make(Marketing\FormGuard::class), $c->make(Marketing\Turnstile::class)));
        $c->make(Marketing\MarketingEvents::class)->listen($c->make(\CoreCommerce\Core\Hooks\HookService::class));
        // Turnstile loads a script and a frame from Cloudflare: allow them in the Content-Security-Policy, but only while it is on.
        try {
            if ($c->make(Marketing\Turnstile::class)->enabled()) {
                $csp = $c->make(\App\Security\CspPolicy::class);

                foreach (['script-src', 'frame-src', 'connect-src'] as $directive) {
                    $csp->allow($directive, Marketing\Turnstile::ORIGIN);
                }
            }
        } catch (\Throwable $e) {
            // The database may not be ready (installer): the form is simply not protected by Turnstile then.
        }
        \App\Http\CsrfExemptions::add(Controllers\NewsletterController::ONE_CLICK_PATTERN);
        \App\Http\CsrfExemptions::add(Controllers\NewsletterController::WEBHOOK_PATTERN);
        ModuleLoader::views('mailer', $dir . DIRECTORY_SEPARATOR . 'views');
    }

    public function boot(Application $app): void
    {
        $app->make('translator')->addPath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lang');
        AdminMenu::add('mailer', '/admin/mailer', 'mail');

        $n = 'Modules\Mailer\Controllers\NewsletterController@';
        RouteLoader::post('/newsletter/subscribe', $n . 'subscribe');
        RouteLoader::get('/newsletter/confirm/{token}', $n . 'confirmPage');
        RouteLoader::post('/newsletter/confirm/{token}', $n . 'confirm');
        RouteLoader::get('/newsletter/unsubscribe/{token}', $n . 'unsubscribePage');
        RouteLoader::post('/newsletter/unsubscribe/{token}', $n . 'unsubscribe');
        RouteLoader::post('/newsletter/one-click/{token}', $n . 'oneClick');
        RouteLoader::post('/newsletter/webhook/{provider}/{secret}', $n . 'webhook');

        RouteLoader::group(['prefix' => '/admin', 'middleware' => ['admin']], function () {
            RouteLoader::get('/mailer', 'Modules\Mailer\Controllers\MailerController@index');
            RouteLoader::post('/mailer', 'Modules\Mailer\Controllers\MailerController@save');
            RouteLoader::post('/mailer/test', 'Modules\Mailer\Controllers\MailerController@test');
            RouteLoader::post('/mailer/templates/{code}', 'Modules\Mailer\Controllers\MailerController@saveTemplate');
            RouteLoader::post('/mailer/templates/{code}/reset', 'Modules\Mailer\Controllers\MailerController@resetTemplate');
            $m = 'Modules\Mailer\Controllers\MarketingController@';
            RouteLoader::post('/mailer/marketing/settings', $m . 'settings');
            RouteLoader::post('/mailer/marketing/reconfirm', $m . 'reconfirm');
            RouteLoader::post('/mailer/marketing/worker', $m . 'worker');
            RouteLoader::post('/mailer/marketing/webhook', $m . 'webhookSecret');
            RouteLoader::post('/mailer/marketing/webhook-key', $m . 'webhookKey');
            RouteLoader::post('/mailer/marketing/turnstile', $m . 'turnstile');
            RouteLoader::get('/mailer/marketing/export', $m . 'export');
            $k = 'Modules\Mailer\Controllers\CampaignController@';
            RouteLoader::post('/mailer/campaigns', $k . 'save');
            RouteLoader::post('/mailer/campaigns/preview', $k . 'preview');
            RouteLoader::post('/mailer/campaigns/{id}', $k . 'save');
            RouteLoader::post('/mailer/campaigns/{id}/cancel', $k . 'cancel');
            RouteLoader::post('/mailer/campaigns/{id}/resume', $k . 'resume');
            RouteLoader::post('/mailer/campaigns/{id}/delete', $k . 'delete');
            RouteLoader::post('/mailer/marketing/{id}/delete', $m . 'delete');
            RouteLoader::post('/mailer/marketing/{id}/resend', $m . 'resend');
            RouteLoader::post('/mailer/queue/{id}/retry', 'Modules\Mailer\Controllers\MailerController@retry');
            RouteLoader::post('/mailer/queue/{id}/delete', 'Modules\Mailer\Controllers\MailerController@delete');
        });
    }
}
