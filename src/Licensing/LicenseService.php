<?php

declare(strict_types=1);

namespace App\Licensing;

use App\Services\SettingsService;

/**
 * Licenses of paid plugins.
 *
 * The rules (one year of updates; what happens after depends on the plugin):
 *  - A paid plugin can be switched on only when the shop holds a valid token for it: signed by the license server, for this
 *    product and for THIS domain.
 *  - The token says until which date updates are included. By default the plugin then keeps working, but a version released
 *    later cannot be installed until a new key is activated (state "ended").
 *  - A plugin may ask for a grace period in plugin.json (license_grace_days, for example 14): after the date it keeps working
 *    for that many days (state "grace", the administrator is told), then it is not loaded until a new key is activated
 *    (state "stopped"). In the grace period a version released after the date still cannot be installed.
 *  - The key itself is used once, to get the token, and is not kept.
 */
class LicenseService
{
    public const DEFAULT_SERVER = 'https://corecommerce.website/license/api.php';
    private const KEY_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{7,99}$/';
    private const ERRORS = ['key_format', 'unknown_key', 'domain_mismatch', 'wrong_product', 'revoked', 'expired', 'rate_limited', 'server'];

    public function __construct(
        private SettingsService $settings,
        private LicenseKeys $keys,
        private LicenseHttp $http,
        private string $domain,
        private string $serverUrl = self::DEFAULT_SERVER,
        private ?\Closure $today = null
    ) {
    }

    /** The host of the shop as the license sees it: lower case, no "www.", no port. */
    public static function domainOf(string $url): string
    {
        $host = strtolower((string) (parse_url(str_contains($url, '://') ? $url : 'http://' . $url, PHP_URL_HOST) ?? ''));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /**
     * Gets a token for a key and keeps it.
     *
     * @return array{ok:bool,error:?string}
     */
    public function activate(string $slug, string $licenseKey): array
    {
        $licenseKey = trim($licenseKey);

        if (!$this->validSlug($slug) || preg_match(self::KEY_PATTERN, $licenseKey) !== 1) {
            return $this->fail('license_error_key_format');
        }

        if ($this->domain === '') {
            return $this->fail('license_error_no_domain');
        }

        try {
            $answer = $this->http->post($this->serverUrl, ['action' => 'activate', 'product' => $slug, 'key' => $licenseKey, 'domain' => $this->domain]);
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        if (($answer['ok'] ?? false) !== true || !is_string($answer['token'] ?? null)) {
            $code = is_string($answer['error'] ?? null) && in_array($answer['error'], self::ERRORS, true) ? $answer['error'] : 'server';

            return $this->fail('license_error_' . $code);
        }

        try {
            $this->check($slug, $answer['token']);
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        $this->settings->setMany(['license.' . str_replace('-', '_', $slug) . '.token' => $answer['token']]);

        return ['ok' => true, 'error' => null];
    }

    /**
     * @param ?int $graceDays license_grace_days of the plugin; null = the plugin never stops
     * @return array{state:string,updates_until:?string,domain:?string,grace_until:?string}
     *         state: none (no valid token), active (term not over), ended (term over: works, no new versions; no grace period set),
     *         grace (term over, grace period running: works, no new versions), stopped (grace is over: the plugin does not run).
     *         grace_until is the last day the plugin runs without a new key (null without a grace period).
     */
    public function info(string $slug, ?int $graceDays = null): array
    {
        $none = ['state' => 'none', 'updates_until' => null, 'domain' => null, 'grace_until' => null];

        if (!$this->validSlug($slug)) {
            return $none;
        }

        $token = (string) $this->settings->get('license.' . str_replace('-', '_', $slug) . '.token', '');

        if ($token === '') {
            return $none;
        }

        try {
            $data = $this->check($slug, $token);
        } catch (\RuntimeException) {
            return $none;
        }

        $today = $this->today();
        $graceUntil = $graceDays !== null && $graceDays > 0 ? gmdate('Y-m-d', (int) strtotime($data['updates_until'] . ' 00:00:00 UTC') + $graceDays * 86400) : null;

        if ($data['updates_until'] >= $today) {
            $state = 'active';
        } elseif ($graceUntil === null) {
            $state = 'ended';
        } else {
            $state = $graceUntil >= $today ? 'grace' : 'stopped';
        }

        return ['state' => $state, 'updates_until' => $data['updates_until'], 'domain' => $data['domain'], 'grace_until' => $graceUntil];
    }

    /** May the plugin run? Yes with a valid token, also after the term, unless the plugin has a grace period and it is over. */
    public function allowsRun(string $slug, ?int $graceDays = null): bool
    {
        return !in_array($this->info($slug, $graceDays)['state'], ['none', 'stopped'], true);
    }

    /** May a version released on this date (YYYY-MM-DD) be installed? */
    public function allowsVersionFrom(string $slug, string $releasedAt): bool
    {
        $info = $this->info($slug);

        return $info['updates_until'] !== null && LicenseToken::isDate($releasedAt) && $releasedAt <= $info['updates_until'];
    }

    /**
     * @return array{product:string,domain:string,key:string,issued_at:string,updates_until:string}
     * @throws \RuntimeException message = translation key
     */
    private function check(string $slug, string $token): array
    {
        $data = LicenseToken::verify($token, $this->keys->raw());

        if ($data['product'] !== $slug) {
            throw new \RuntimeException('license_error_wrong_product');
        }

        if ($data['domain'] !== $this->domain) {
            throw new \RuntimeException('license_error_domain_mismatch');
        }

        return $data;
    }

    private function today(): string
    {
        return $this->today !== null ? (string) ($this->today)() : gmdate('Y-m-d');
    }

    private function validSlug(string $slug): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $slug) === 1;
    }

    /** @return array{ok:false,error:string} */
    private function fail(string $key): array
    {
        return ['ok' => false, 'error' => $key];
    }
}
