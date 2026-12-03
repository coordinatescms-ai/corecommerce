<?php

declare(strict_types=1);

namespace Modules\Mailer;

use App\Mail\Contracts\MailTransportInterface;
use App\Mail\MailConfig;
use App\Mail\MailMessage;
use App\Mail\MailResult;
use App\Mail\PhpMailerTransport;
use App\Services\MailSettingsService;
use CoreCommerce\Core\Application;
use Modules\Mailer\Api\ApiTransport;
use Modules\Mailer\Api\BrevoDriver;
use Modules\Mailer\Api\SendGridDriver;

/** Sends with the driver chosen on the module page: smtp (the core PHPMailer transport), log (storage/logs/mail.log), brevo or sendgrid (HTTP API). */
final class MailerTransport implements MailTransportInterface
{
    public function __construct(private MailerSettings $settings, private MailTransportInterface $builtin, private MailSettingsService $mail, private MailQueue $queue, private ApiTransport $api, private MailTemplates $templates)
    {
    }

    /** Queue on and not an "immediate" letter: the letter is stored and sent in the background; otherwise it goes out now. */
    public function send(MailMessage $message): MailResult
    {
        $message = $this->templates->apply($message, $this->locale(), $this->store());

        if (!$message->immediate && $this->settings->queueEnabled()) {
            $this->queue->enqueue($message);

            return new MailResult(true, null, 'module', 'queue');
        }

        return $this->sendNow($message);
    }

    private function locale(): string
    {
        try {
            return (string) Application::getInstance()->make('translator')->getLocale();
        } catch (\Throwable $e) {
            return 'en';
        }
    }

    private function store(): string
    {
        try {
            return (string) Application::getInstance()->make(\App\Support\StoreInfo::class)->getName();
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function sendNow(MailMessage $message): MailResult
    {
        $driver = $this->settings->driver();

        if ($driver === 'brevo' || $driver === 'sendgrid') {
            return $this->api->send($driver === 'brevo' ? new BrevoDriver() : new SendGridDriver(), $message);
        }

        if ($driver !== 'log' || !$this->builtin instanceof PhpMailerTransport) {
            return $this->builtin->send($message);
        }

        $known = $this->mail->resolve($message->only);
        $config = new MailConfig('log', '', 0, '', '', 'none', $known?->fromAddress ?: 'noreply@localhost', $known?->fromName ?? '', 'module');

        return $this->builtin->deliver($config, $message);
    }
}
