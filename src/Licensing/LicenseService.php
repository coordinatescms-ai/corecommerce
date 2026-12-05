<?php

declare(strict_types=1);

namespace App\Licensing;

use App\Services\SettingsService;

/**
 * Licenses of paid plugins.
 *
 * The rules (one year of updates, then the plugin keeps working):
 *  - A paid plugin can be switched on only when the shop holds a valid token for it: signed by the license server, for this
 *    product and for THIS domain.
 *  - The token says until which date updates are included. After that date the plugin keeps working, but a version released
 *    later cannot be installed until a new key is activated.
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
     * @return array{state:string,updates_until:?string,domain:?string}  state: none (no valid token), active (updates included), expired (works, no new versions)
     */
    public function info(string $slug): array
    {
        $none = ['state' => 'none', 'updates_until' => null, 'domain' => null];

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

        return ['state' => $data['updates_until'] >= $this->today() ? 'active' : 'expired', 'updates_until' => $data['updates_until'], 'domain' => $data['domain']];
    }

    /** May the plugin run? Yes as soon as a valid token exists, also after the year of updates is over. */
    public function allowsRun(string $slug): bool
    {
        return $this->info($slug)['state'] !== 'none';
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
