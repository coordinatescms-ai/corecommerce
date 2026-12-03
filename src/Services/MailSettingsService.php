<?php

namespace App\Services;

use App\Mail\MailConfig;
use App\Security\SecretBox;
use CoreCommerce\Core\Application;

/**
 * Mail settings. Two places keep them:
 *   1) the database (Settings → General → "Mail settings (SMTP)"; keys mail.*, the password is encrypted with APP_KEY),
 *   2) .env (MAIL_*), the fallback.
 * Everywhere in the shop mail is sent with resolve(): the database settings when a host is set there, otherwise .env.
 * The sender (address, name) is taken from the database when set there, otherwise from .env (each field separately).
 * Errors are translation keys indexed by field.
 */
class MailSettingsService
{
    public const PREFIX = 'mail.';
    public const SOURCE_DATABASE = 'database';
    public const SOURCE_ENV = 'env';
    public const HOST_MAX = 253;
    public const USERNAME_MAX = 255;
    public const PASSWORD_MAX = 255;
    public const EMAIL_MAX = 254;
    public const NAME_MAX = 100;

    public function __construct(private SettingsService $settings)
    {
    }

    /**
     * What the form shows. The password is never sent back to the page: only whether one is stored.
     *
     * @return array{host:string,port:string,username:string,has_password:bool,encryption:string,from_address:string,from_name:string,test_to:string,test_use_db:bool}
     */
    public function formValues(): array
    {
        $s = $this->settings->all();
        $get = fn (string $key): string => (string) ($s[self::PREFIX . $key] ?? '');
        $encryption = $get('encryption');

        return [
            'host' => $get('host'), 'port' => $get('port'), 'username' => $get('username'), 'has_password' => $get('password') !== '',
            'encryption' => in_array($encryption, MailConfig::ENCRYPTIONS, true) ? $encryption : 'none',
            'from_address' => $get('from_address'), 'from_name' => $get('from_name'),
            'test_to' => $get('test_to'), 'test_use_db' => ($s[self::PREFIX . 'test_use_db'] ?? '0') === '1',
        ];
    }

    /**
     * @param array $input raw $_POST
     * @return array{saved:bool,errors:array<string,string>,params:array<string,array>,values:array<string,mixed>}
     */
    public function save(array $input): array
    {
        $errors = [];
        $params = [];
        $text = fn (string $key, int $max): string => is_string($input[$key] ?? null) ? mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/', '', $input[$key]) ?? ''), 0, $max + 1) : '';
        $current = $this->formValues();
        $values = [
            'host' => $text('host', self::HOST_MAX), 'port' => $text('port', 6), 'username' => $text('username', self::USERNAME_MAX),
            'encryption' => is_string($input['encryption'] ?? null) ? $input['encryption'] : '',
            'from_address' => strtolower($text('from_address', self::EMAIL_MAX)), 'from_name' => $text('from_name', self::NAME_MAX),
            'has_password' => $current['has_password'], 'test_to' => $current['test_to'], 'test_use_db' => $current['test_use_db'],
        ];
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        $clearPassword = ($input['clear_password'] ?? '') === '1';

        if ($values['host'] !== '' && !self::isValidHost($values['host'])) {
            $errors['host'] = 'error_mail_host';
        } elseif (mb_strlen($values['host']) > self::HOST_MAX) {
            $errors['host'] = 'error_mail_host';
        }

        if ($values['port'] !== '' && (!ctype_digit($values['port']) || (int) $values['port'] < 1 || (int) $values['port'] > 65535)) {
            $errors['port'] = 'error_mail_port';
        }

        if (!in_array($values['encryption'], MailConfig::ENCRYPTIONS, true)) {
            $errors['encryption'] = 'error_mail_encryption';
        }

        if (mb_strlen($values['username']) > self::USERNAME_MAX) {
            $errors['username'] = 'error_mail_too_long';
            $params['username'] = ['max' => self::USERNAME_MAX];
        }

        if (mb_strlen($password) > self::PASSWORD_MAX || str_contains($password, "\0")) {
            $errors['password'] = 'error_mail_password';
        }

        if ($values['from_address'] !== '' && (strlen($values['from_address']) > self::EMAIL_MAX || !filter_var($values['from_address'], FILTER_VALIDATE_EMAIL))) {
            $errors['from_address'] = 'error_email_invalid';
        }

        if (mb_strlen($values['from_name']) > self::NAME_MAX) {
            $errors['from_name'] = 'error_mail_too_long';
            $params['from_name'] = ['max' => self::NAME_MAX];
        }

        $box = $this->box();
        $storedPassword = null;

        if ($password !== '' && !isset($errors['password'])) {
            $storedPassword = $box->encrypt($password);

            if ($storedPassword === null) {
                $errors['password'] = 'error_mail_need_app_key';
            }
        }

        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        $rows = [
            self::PREFIX . 'host' => $values['host'] !== '' ? $values['host'] : null,
            self::PREFIX . 'port' => $values['port'] !== '' ? $values['port'] : null,
            self::PREFIX . 'username' => $values['username'] !== '' ? $values['username'] : null,
            self::PREFIX . 'encryption' => $values['encryption'],
            self::PREFIX . 'from_address' => $values['from_address'] !== '' ? $values['from_address'] : null,
            self::PREFIX . 'from_name' => $values['from_name'] !== '' ? $values['from_name'] : null,
        ];

        if ($storedPassword !== null) {
            $rows[self::PREFIX . 'password'] = $storedPassword;
        } elseif ($clearPassword || $values['username'] === '') {
            // No user name = no authentication: an old password must not stay behind.
            $rows[self::PREFIX . 'password'] = null;
        }

        $this->settings->setMany($rows);
        $values['has_password'] = isset($rows[self::PREFIX . 'password']) ? $rows[self::PREFIX . 'password'] !== null : $current['has_password'];

        return ['saved' => true, 'errors' => [], 'params' => [], 'values' => $values];
    }

    /**
     * Who the letters come from, independent of the sending method: the database first, .env for what is empty (used by API drivers).
     *
     * @return array{address:string,name:string}
     */
    public function sender(): array
    {
        $env = $this->env();
        $s = $this->settings->all();
        $address = (string) ($s[self::PREFIX . 'from_address'] ?? '');
        $name = (string) ($s[self::PREFIX . 'from_name'] ?? '');

        return ['address' => $address !== '' ? $address : (string) $env['from_address'], 'name' => $name !== '' ? $name : (string) $env['from_name']];
    }

    /** Remembers the "test e-mail" and the checkbox of the System page. */
    public function saveTest(string $to, bool $useDatabase): void
    {
        $this->settings->setMany([self::PREFIX . 'test_to' => $to !== '' ? $to : null, self::PREFIX . 'test_use_db' => $useDatabase ? '1' : '0']);
    }

    /**
     * The settings to send with.
     *
     * @param string|null $only null = the database when it has a host, else .env; 'database' / 'env' = exactly that place (used by the test)
     * @return MailConfig|null null when the chosen place has no usable settings
     */
    public function resolve(?string $only = null): ?MailConfig
    {
        $env = $this->env();
        $s = $this->settings->all();
        $get = fn (string $key): string => (string) ($s[self::PREFIX . $key] ?? '');
        $dbHost = $get('host');
        $useDatabase = $only === self::SOURCE_DATABASE || ($only === null && $dbHost !== '');

        // A test of ".env" must be a test of .env alone, sender included; otherwise each sender field falls back separately.
        $fromAddress = $only !== self::SOURCE_ENV && $get('from_address') !== '' ? $get('from_address') : (string) $env['from_address'];
        $fromName = $only !== self::SOURCE_ENV && $get('from_name') !== '' ? $get('from_name') : (string) $env['from_name'];

        if ($useDatabase) {
            if ($dbHost === '') {
                return null;
            }

            $encryption = in_array($get('encryption'), MailConfig::ENCRYPTIONS, true) ? $get('encryption') : 'none';
            $port = ctype_digit($get('port')) && (int) $get('port') > 0 ? (int) $get('port') : MailConfig::DEFAULT_PORTS[$encryption];
            $password = $get('password') !== '' ? ($this->box()->decrypt($get('password')) ?? '') : '';

            return new MailConfig('smtp', $dbHost, $port, $get('username'), $password, $encryption, $fromAddress, $fromName, self::SOURCE_DATABASE);
        }

        if ($env['mailer'] === 'log') {
            return new MailConfig('log', '', 0, '', '', 'none', $fromAddress, $fromName, self::SOURCE_ENV);
        }

        if ($env['host'] === '') {
            return null;
        }

        $encryption = in_array($env['encryption'], MailConfig::ENCRYPTIONS, true) ? $env['encryption'] : 'none';

        return new MailConfig('smtp', $env['host'], $env['port'], $env['username'], $env['password'], $encryption, $fromAddress, $fromName, self::SOURCE_ENV);
    }

    /** True when the stored database password cannot be read any more (APP_KEY changed): the form tells the administrator to enter it again. */
    public function passwordUnreadable(): bool
    {
        $stored = (string) ($this->settings->all()[self::PREFIX . 'password'] ?? '');

        return $stored !== '' && $this->box()->decrypt($stored) === null;
    }

    public static function isValidHost(string $host): bool
    {
        if (strlen($host) > self::HOST_MAX) {
            return false;
        }

        return (bool) preg_match('/^(?=.{1,253}$)([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/', $host)
            || filter_var($host, FILTER_VALIDATE_IP) !== false;
    }

    /** @return array{mailer:string,host:string,port:int,username:string,password:string,encryption:string,from_address:string,from_name:string} .env values, "null"/empty = not set */
    private function env(): array
    {
        $mail = (array) (Application::getInstance()->getConfig('mail') ?? []);
        $clean = function (mixed $value): string {
            $text = is_scalar($value) ? trim((string) $value) : '';

            return in_array(strtolower($text), ['null', '(null)', 'none', 'false'], true) ? '' : $text;
        };
        $encryption = strtolower($clean($mail['encryption'] ?? ''));
        $encryption = $encryption === 'starttls' ? 'tls' : $encryption;
        $port = $clean($mail['port'] ?? '');
        $mailer = strtolower($clean($mail['mailer'] ?? 'smtp'));

        return [
            'mailer' => $mailer === 'log' ? 'log' : 'smtp', 'host' => $clean($mail['host'] ?? ''),
            'port' => ctype_digit($port) && (int) $port > 0 ? (int) $port : (MailConfig::DEFAULT_PORTS[$encryption] ?? 25),
            'username' => $clean($mail['username'] ?? ''), 'password' => $clean($mail['password'] ?? ''), 'encryption' => $encryption === '' ? 'none' : $encryption,
            'from_address' => $clean($mail['from']['address'] ?? ''), 'from_name' => $clean($mail['from']['name'] ?? ''),
        ];
    }

    private function box(): SecretBox
    {
        return new SecretBox((string) (Application::getInstance()->getConfig('app.key') ?? ''));
    }
}
