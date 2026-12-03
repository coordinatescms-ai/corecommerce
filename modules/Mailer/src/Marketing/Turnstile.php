<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

use App\Services\SettingsService;

/**
 * Cloudflare Turnstile on the public subscription form: an optional extra protection on top of FormGuard.
 * It works only when the administrator turned it on and saved both keys; otherwise the form behaves as before.
 * The check is made on the server (siteverify). If Cloudflare cannot be reached the request is refused
 * (a robot must not pass because of an outage) with a message that asks to try again later.
 */
final class Turnstile
{
    public const ON = 'mailer.mk.ts_on';
    public const SITE = 'mailer.mk.ts_site';
    public const SECRET = 'mailer.mk.ts_secret';
    public const ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    public const SCRIPT = 'https://challenges.cloudflare.com/turnstile/v0/api.js';
    public const FIELD = 'cf-turnstile-response';
    public const ORIGIN = 'https://challenges.cloudflare.com';

    public const OK = 'ok';
    public const FAILED = 'failed';
    public const UNAVAILABLE = 'unavailable';

    private const SITE_PATTERN = '/^[0-9]x[A-Za-z0-9_-]{16,60}$/';
    private const SECRET_PATTERN = '/^[0-9]x[A-Za-z0-9_-]{16,80}$/';
    private const TIMEOUT = 8;

    public function __construct(private SettingsService $settings)
    {
    }

    public function siteKey(): string
    {
        $v = (string) ($this->settings->all()[self::SITE] ?? '');

        return preg_match(self::SITE_PATTERN, $v) ? $v : '';
    }

    public function hasSecret(): bool
    {
        return preg_match(self::SECRET_PATTERN, (string) ($this->settings->all()[self::SECRET] ?? '')) === 1;
    }

    public function switchedOn(): bool
    {
        return ($this->settings->all()[self::ON] ?? '0') === '1';
    }

    /** The widget is shown and the answer is checked only when it is on and both keys are valid. */
    public function enabled(): bool
    {
        return $this->switchedOn() && $this->siteKey() !== '' && $this->hasSecret();
    }

    /**
     * @return string|null translation key of the error; an empty secret keeps the saved one
     */
    public function save(bool $on, string $site, string $secret): ?string
    {
        $site = trim($site);
        $secret = trim($secret);

        if ($site !== '' && !preg_match(self::SITE_PATTERN, $site)) {
            return 'newsletter_error_ts_site';
        }

        if ($secret !== '' && !preg_match(self::SECRET_PATTERN, $secret)) {
            return 'newsletter_error_ts_secret';
        }

        $values = [self::SITE => $site !== '' ? $site : null];

        if ($secret !== '') {
            $values[self::SECRET] = $secret;
        }

        if ($on && ($site === '' || ($secret === '' && !$this->hasSecret()))) {
            return 'newsletter_error_ts_keys';
        }

        $values[self::ON] = $on ? '1' : '0';
        $this->settings->setMany($values);

        return null;
    }

    /** @return string OK|FAILED|UNAVAILABLE */
    public function verify(string $token, string $ip): string
    {
        if (!$this->enabled()) {
            return self::OK;
        }

        if ($token === '' || strlen($token) > 2048) {
            return self::FAILED;
        }

        $url = self::endpoint();
        $loopback = str_starts_with($url, 'http://');
        $fields = ['secret' => (string) ($this->settings->all()[self::SECRET] ?? ''), 'response' => $token];

        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            $fields['remoteip'] = $ip;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_PROTOCOLS => $loopback ? CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_MAXFILESIZE => 65536,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $status >= 500 || $status === 0) {
            error_log('Turnstile check unavailable: ' . preg_replace('~https?://\S+~', '[url]', $error));

            return self::UNAVAILABLE;
        }

        $data = json_decode((string) $raw, true);

        if (is_array($data) && ($data['success'] ?? false) === true) {
            return self::OK;
        }

        // A wrong secret key is a mistake of the owner, not of the visitor: write it to the log so it can be found.
        if (is_array($data) && in_array('invalid-input-secret', (array) ($data['error-codes'] ?? []), true)) {
            error_log('Turnstile secret key was rejected by Cloudflare.');
        }

        return self::FAILED;
    }

    /** Tests may point the check to a local server (http://127.0.0.1 only), like the API mail drivers. */
    public static function endpoint(): string
    {
        $override = $_ENV['MAILER_TURNSTILE_URL'] ?? getenv('MAILER_TURNSTILE_URL');

        if (is_string($override) && $override !== '') {
            $parts = parse_url($override);
            $host = is_array($parts) ? ($parts['host'] ?? '') : '';
            $scheme = is_array($parts) ? ($parts['scheme'] ?? '') : '';

            if ($scheme === 'https' || ($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true))) {
                return $override;
            }
        }

        return self::ENDPOINT;
    }
}
