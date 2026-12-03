<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

use App\Services\Mailer;
use App\Support\Queue\DatabaseQueue;
use App\Support\Queue\JobHandlerInterface;
use CoreCommerce\Core\Application;

/**
 * Queue job "mailer.campaign": one portion of one campaign. Each run sends at most "letters per minute" (and never more than the daily
 * limit allows) and then queues the next run a minute later, so the mail server is never flooded and the letters of the shop (orders,
 * password reset) go out between the portions without waiting. A letter goes to a subscriber at most once (Campaigns::claim).
 * Five failures in a row pause the campaign (a wrong password of the mail server must not burn through the whole list).
 */
final class CampaignJob implements JobHandlerInterface
{
    public const JOB = 'mailer.campaign';
    public const PORTION_DELAY = 60;
    public const DAY_WAIT = 900;

    public function __construct(private Campaigns $campaigns, private MarketingSettings $settings, private DatabaseQueue $queue, private CampaignMail $mail = new CampaignMail())
    {
    }

    /** Puts the first run of a started campaign in the queue (a scheduled one wakes up at its time). */
    public function schedule(int $campaignId, ?string $scheduledUtc = null): void
    {
        $delay = $scheduledUtc !== null ? max(0, strtotime($scheduledUtc . ' UTC') - time()) : 0;
        $this->queue->push(self::JOB, ['id' => $campaignId], min($delay, 3600));
    }

    public function handle(array $payload): void
    {
        $row = $this->campaigns->find((int) ($payload['id'] ?? 0));

        if ($row === null) {
            return;
        }

        $id = (int) $row['id'];

        if ($row['status'] === 'scheduled') {
            if (strtotime((string) $row['scheduled_at'] . ' UTC') > time()) {
                $this->schedule($id, (string) $row['scheduled_at']);   // woke up early: wait again

                return;
            }

            $this->campaigns->begin($id, $this->campaigns->audience((string) $row['locale']));
            $row = $this->campaigns->find($id);
        }

        if ($row === null || $row['status'] !== 'sending') {
            return;   // cancelled, paused or finished meanwhile
        }

        $room = $this->settings->perMinute();

        if ($this->settings->perDay() > 0) {
            $room = min($room, $this->settings->perDay() - $this->campaigns->sentToday());
        }

        if ($room < 1) {
            $this->queue->push(self::JOB, ['id' => $id], self::DAY_WAIT);   // today's limit is used up

            return;
        }

        $batch = $this->campaigns->nextSubscribers((string) $row['locale'], (int) $row['last_subscriber_id'], $room);

        foreach ($batch as $sub) {
            if (!$this->campaigns->claim($id, $sub['id'])) {
                $this->campaigns->advance($id, $sub['id']);
                continue;
            }

            $result = $this->send($row, $sub);
            $this->campaigns->record($id, $sub['id'], $result['ok'], (string) $result['error']);

            if (!$result['ok'] && (int) ($this->campaigns->find($id)['fail_streak'] ?? 0) >= Campaigns::MAX_FAIL_STREAK) {
                $this->campaigns->setStatus($id, 'paused', ['sending']);

                return;
            }
        }

        if (count($batch) < $room) {
            $this->campaigns->setStatus($id, 'finished', ['sending']);

            return;
        }

        $this->queue->push(self::JOB, ['id' => $id], self::PORTION_DELAY);
    }

    /** A test letter: the same text, a sample unsubscribe address, "[TEST]" in the subject. */
    public function sendTest(array $values, string $to, string $locale): array
    {
        return $this->send(['subject' => '[TEST] ' . $values['subject'], 'body' => $values['body'], 'format' => $values['format'] ?? 'text'], ['email' => $to, 'locale' => $locale, 'token' => str_repeat('x', 43)]);
    }

    /**
     * The letter of a campaign in the language $locale (the texts around it come from the translation files of the module).
     *
     * @return array{subject:string,text:string,html:string}
     */
    public function render(array $campaign, string $locale, string $unsubscribeUrl): array
    {
        $app = Application::getInstance();
        $translator = $app->make('translator');
        $store = (string) $app->make(\App\Support\StoreInfo::class)->getName();

        return $this->mail->build(
            $campaign,
            $store,
            $locale,
            $unsubscribeUrl,
            MarketingText::fill($translator->trans('newsletter_mail_lead', [], $locale), ['store' => $store]),
            $translator->trans('newsletter_mail_unsub_label', [], $locale),
            MarketingText::fill($translator->trans('newsletter_mail_footer', [], $locale), ['link' => $unsubscribeUrl])
        );
    }

    /** @return array{ok:bool,error:?string} */
    private function send(array $campaign, array $sub): array
    {
        $app = Application::getInstance();
        $translator = $app->make('translator');
        $mailLocales = $app->make(\Modules\Mailer\MailLocales::class);
        $locale = $mailLocales->pick((string) $sub['locale'], \Modules\Mailer\MailLocales::NEWSLETTER_KEYS);
        $previous = $translator->getLocale();
        $translator->setLocale($locale);
        $base = rtrim((string) $app->getConfig('app.url'), '/');

        try {
            $letter = $this->render($campaign, $locale, $base . '/newsletter/unsubscribe/' . $sub['token']);
            $result = $app->make(Mailer::class)->send($sub['email'], $letter['subject'], $letter['text'], $letter['html'], null, true, null, [], [
                'List-Unsubscribe' => '<' . $base . '/newsletter/one-click/' . $sub['token'] . '>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ]);
        } finally {
            $translator->setLocale($previous);
        }

        return ['ok' => (bool) $result['ok'], 'error' => $result['error']];
    }
}
