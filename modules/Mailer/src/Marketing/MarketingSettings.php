<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

use App\Services\SettingsService;

/** Settings of the marketing part: double opt-in and which subscription forms are shown (all forms are off until the administrator turns them on). */
final class MarketingSettings
{
    public const FORMS = ['footer', 'checkout', 'register'];
    private const OPTIN_KEY = 'mailer.mk.optin';

    public function __construct(private SettingsService $settings)
    {
    }

    /** Double opt-in: the address is used only after the owner follows the link of the confirmation letter. On by default. */
    public function doubleOptIn(): bool
    {
        return ($this->settings->all()[self::OPTIN_KEY] ?? '1') !== '0';
    }

    public function formEnabled(string $form): bool
    {
        return in_array($form, self::FORMS, true) && ($this->settings->all()['mailer.mk.form_' . $form] ?? '0') === '1';
    }

    public const WEBHOOK_KEY = 'mailer.mk.webhook_secret';
    public const SENDGRID_KEY = 'mailer.mk.sendgrid_key';

    /** The secret part of the address the mail services call (empty = no address made yet, the webhook is closed). */
    public function webhookSecret(): string
    {
        $v = $this->settings->all()[self::WEBHOOK_KEY] ?? '';

        return preg_match('/^[a-f0-9]{40}$/', $v) ? $v : '';
    }

    /** A new secret: the old address stops working at once. */
    public function newWebhookSecret(): string
    {
        $secret = bin2hex(random_bytes(20));
        $this->settings->setMany([self::WEBHOOK_KEY => $secret]);

        return $secret;
    }

    /** The public key of the SendGrid "signed event webhook" (base64, no PEM lines); empty = not used. */
    public function sendgridKey(): string
    {
        return (string) ($this->settings->all()[self::SENDGRID_KEY] ?? '');
    }

    /** @return string|null translation key of the error; an empty value removes the key */
    public function saveSendgridKey(string $input): ?string
    {
        $key = preg_replace('/\s+/', '', preg_replace('/-----[A-Z ]+-----/', '', $input) ?? '') ?? '';

        if ($key !== '' && (strlen($key) > 400 || !Webhooks::validKey($key))) {
            return 'newsletter_error_wh_key';
        }

        $this->settings->setMany([self::SENDGRID_KEY => $key !== '' ? $key : null]);

        return null;
    }

    public const PER_MINUTE_MAX = 1000;
    public const PER_DAY_MAX = 1000000;

    /** Letters of a campaign per minute (the queue sends in portions of this size once a minute; the shop's own letters are not counted or delayed). */
    public function perMinute(): int
    {
        $v = $this->settings->all()['mailer.mk.per_minute'] ?? '30';

        return ctype_digit($v) && (int) $v >= 1 && (int) $v <= self::PER_MINUTE_MAX ? (int) $v : 30;
    }

    /** Letters of all campaigns per calendar day; 0 = no daily limit. */
    public function perDay(): int
    {
        $v = $this->settings->all()['mailer.mk.per_day'] ?? '1000';

        return ctype_digit($v) && (int) $v <= self::PER_DAY_MAX ? (int) $v : 1000;
    }

    /** @param array $input raw $_POST
     * @return array<string,string> errors by field (translation keys); nothing is saved when there is one */
    public function saveLimits(array $input): array
    {
        $errors = [];
        $min = is_string($input['per_minute'] ?? null) ? trim($input['per_minute']) : '';
        $day = is_string($input['per_day'] ?? null) ? trim($input['per_day']) : '';

        if (!ctype_digit($min) || (int) $min < 1 || (int) $min > self::PER_MINUTE_MAX) {
            $errors['per_minute'] = 'newsletter_error_per_minute';
        }

        if (!ctype_digit($day) || (int) $day > self::PER_DAY_MAX) {
            $errors['per_day'] = 'newsletter_error_per_day';
        }

        if ($errors === []) {
            $this->settings->setMany(['mailer.mk.per_minute' => (string) (int) $min, 'mailer.mk.per_day' => (string) (int) $day]);
        }

        return $errors;
    }

    /** @param array $input raw $_POST */
    public function save(array $input): void
    {
        $rows = [self::OPTIN_KEY => ($input['optin'] ?? '') === '1' ? '1' : '0'];

        foreach (self::FORMS as $form) {
            $rows['mailer.mk.form_' . $form] = (is_array($input['forms'] ?? null) ? ($input['forms'][$form] ?? '') : '') === '1' ? '1' : '0';
        }

        $this->settings->setMany($rows);
    }
}
