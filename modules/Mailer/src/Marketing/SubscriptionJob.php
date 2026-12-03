<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

use App\Mail\MailTemplateCatalog;
use App\Services\Mailer;
use App\Support\Queue\DatabaseQueue;
use App\Support\Queue\JobHandlerInterface;
use CoreCommerce\Core\Application;
use Modules\Mailer\MailTemplates;

/**
 * Queue job "mailer.subscribe". The shop events (a checkout, a registration, the profile box) only put such a job in the queue;
 * the work is done in the background and never touches the request of the customer. Actions:
 *   request       email, locale, source, ip   put the address on the list and queue the confirmation letter
 *   unsubscribe   email                       the customer unticked the box in the profile
 *   confirm_mail  id                          send the confirmation letter (a failed send is tried again later)
 */
final class SubscriptionJob implements JobHandlerInterface
{
    public const JOB = 'mailer.subscribe';

    public function __construct(private Subscribers $subscribers, private MarketingSettings $settings, private DatabaseQueue $queue)
    {
    }

    public function handle(array $payload): void
    {
        switch ((string) ($payload['action'] ?? '')) {
            case 'request':
                $this->signup((string) ($payload['email'] ?? ''), (string) ($payload['locale'] ?? ''), (string) ($payload['source'] ?? ''), (string) ($payload['ip'] ?? ''));
                break;
            case 'unsubscribe':
                $this->subscribers->unsubscribeEmail((string) ($payload['email'] ?? ''));
                break;
            case 'confirm_mail':
                $this->sendConfirmation((int) ($payload['id'] ?? 0));
                break;
        }
    }

    /** @return string the result of Subscribers::request() */
    public function signup(string $email, string $locale, string $source, string $ip): string
    {
        $answer = $this->subscribers->request($email, $locale, $source, $ip, $this->settings->doubleOptIn());

        if ($answer['result'] === 'pending') {
            $this->queue->push(self::JOB, ['action' => 'confirm_mail', 'id' => $answer['id']]);
        }

        return $answer['result'];
    }

    /** Queues the confirmation letter of an address already in the list (the "request again" button and the reconfirmation of old consents). */
    public function queueConfirmation(int $id): void
    {
        $this->subscribers->markMailRequested($id);
        $this->queue->push(self::JOB, ['action' => 'confirm_mail', 'id' => $id]);
    }

    private function sendConfirmation(int $id): void
    {
        $row = $id > 0 ? $this->subscribers->find($id) : null;

        if ($row === null || $row['status'] !== 'pending') {
            return;   // deleted, confirmed or unsubscribed meanwhile
        }

        $app = Application::getInstance();
        $translator = $app->make('translator');
        $mailLocales = $app->make(\Modules\Mailer\MailLocales::class);
        $locale = $mailLocales->pick((string) $row['locale'], $mailLocales->keysFor(MailTemplateCatalog::MARKETING_CONFIRM), MailTemplateCatalog::MARKETING_CONFIRM);
        $previous = $translator->getLocale();
        $translator->setLocale($locale);

        try {
            $catalog = MailTemplateCatalog::all()[MailTemplateCatalog::MARKETING_CONFIRM];
            $vars = ['store' => (string) $app->make(\App\Support\StoreInfo::class)->getName(), 'link' => rtrim((string) $app->getConfig('app.url'), '/') . '/newsletter/confirm/' . $row['token']];
            $subject = MailTemplates::fill($translator->trans($catalog['subject'], [], $locale), $vars);
            $text = MailTemplates::fill($translator->trans($catalog['body'], [], $locale), $vars);
            $result = $app->make(Mailer::class)->send((string) $row['email'], $subject, $text, null, null, false, MailTemplateCatalog::MARKETING_CONFIRM, $vars);
        } finally {
            $translator->setLocale($previous);
        }

        if (!$result['ok']) {
            throw new \RuntimeException((string) $result['error']);
        }
    }
}
