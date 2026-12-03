<?php

declare(strict_types=1);

namespace Modules\Mailer;

use App\Services\MailSettingsService;
use App\Security\SecretBox;
use App\Services\SettingsService;
use CoreCommerce\Core\Application;

/**
 * The module's own choice (which driver) on top of the shop's mail settings. The SMTP fields and the sender stay in the core
 * settings (mail.*, MailSettingsService), so there is one place for them and the same validation.
 */
final class MailerSettings
{
    public const TRANSPORT = 'mailer';
    public const DRIVER_KEY = 'mailer.driver';
    public const QUEUE_KEY = 'mailer.queue';
    public const API_KEY = 'mailer.api_key';
    public const API_KEY_MAX = 300;
    public const DRIVERS = ['smtp', 'log', 'brevo', 'sendgrid'];
    public const API_DRIVERS = ['brevo', 'sendgrid'];

    public function __construct(private SettingsService $settings, private MailSettingsService $mail)
    {
    }

    public function driver(): string
    {
        $driver = (string) $this->settings->get(self::DRIVER_KEY, 'smtp');

        return in_array($driver, self::DRIVERS, true) ? $driver : 'smtp';
    }

    public function hasApiKey(): bool
    {
        return (string) $this->settings->get(self::API_KEY, '') !== '';
    }

    /** The saved key, readable ('' when none or APP_KEY changed). */
    public function apiKey(): string
    {
        $stored = (string) $this->settings->get(self::API_KEY, '');

        return $stored === '' ? '' : (string) ($this->box()->decrypt($stored) ?? '');
    }

    private function box(): SecretBox
    {
        return new SecretBox((string) (Application::getInstance()->getConfig('app.key') ?? ''));
    }

    /** Is this kind of letter switched on (letters about orders are off until the administrator turns them on). */
    public function sendEnabled(string $kind): bool
    {
        return (string) $this->settings->get('mailer.send.' . $kind, '0') === '1';
    }

    public function setSendEnabled(string $kind, bool $on): void
    {
        $this->settings->setMany(['mailer.send.' . $kind => $on ? '1' : '0']);
    }

    public function queueEnabled(): bool
    {
        return (string) $this->settings->get(self::QUEUE_KEY, '0') === '1';
    }

    /** True when letters really go through the module (set by saving the page). */
    public function active(): bool
    {
        return (string) $this->settings->get('mail.driver', '') === self::TRANSPORT;
    }

    /**
     * Validates the page and saves it: the driver here, the SMTP fields and the sender by the core service.
     *
     * @return array{saved:bool,errors:array<string,string>,params:array<string,array>,values:array<string,mixed>}
     */
    public function save(array $input): array
    {
        $driver = is_string($input['driver'] ?? null) ? $input['driver'] : '';

        if (!in_array($driver, self::DRIVERS, true)) {
            return ['saved' => false, 'errors' => ['driver' => 'mailer_error_driver'], 'params' => [], 'values' => $this->mail->formValues() + ['driver' => $this->driver(), 'queue' => $this->queueEnabled()]];
        }

        $keyRow = [];
        $keyError = null;
        $newKey = is_string($input['api_key'] ?? null) ? trim($input['api_key']) : '';
        $clearKey = ($input['clear_api_key'] ?? '') === '1';

        if ($newKey !== '' && (strlen($newKey) > self::API_KEY_MAX || !preg_match('/^[A-Za-z0-9._\-]{8,}$/', $newKey))) {
            $keyError = 'mailer_error_api_key';
        } elseif ($newKey !== '') {
            $stored = $this->box()->encrypt($newKey);
            if ($stored === null) {
                $keyError = 'error_mail_need_app_key';
            } else {
                $keyRow = [self::API_KEY => $stored];
            }
        } elseif ($clearKey) {
            $keyRow = [self::API_KEY => null];
        }

        if ($keyError === null && in_array($driver, self::API_DRIVERS, true) && $newKey === '' && ($clearKey || $this->apiKey() === '')) {
            $keyError = 'mailer_error_api_key_required';
        }

        if ($keyError !== null) {
            // Nothing is saved when any field is wrong: the SMTP fields are checked (not saved) by the core service on its own form only.
            $show = fn (string $k, int $max): string => is_string($input[$k] ?? null) ? mb_substr(trim($input[$k]), 0, $max) : '';
            $values = $this->mail->formValues();
            $values = array_merge($values, ['host' => $show('host', 253), 'port' => $show('port', 5), 'username' => $show('username', 255), 'from_address' => $show('from_address', 254), 'from_name' => $show('from_name', 100)]);

            return ['saved' => false, 'errors' => ['api_key' => $keyError], 'params' => [], 'values' => $values + ['driver' => $driver, 'queue' => ($input['queue'] ?? '') === '1']];
        }

        $result = $this->mail->save($input);

        $queue = ($input['queue'] ?? '') === '1';
        $result['values']['driver'] = $driver;
        $result['values']['queue'] = $queue;

        if ($result['saved']) {
            $this->settings->setMany([self::DRIVER_KEY => $driver, self::QUEUE_KEY => $queue ? '1' : '0', 'mail.driver' => self::TRANSPORT] + $keyRow);
        }

        return $result;
    }
}
