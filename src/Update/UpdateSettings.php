<?php

namespace App\Update;

use App\Services\SettingsService;

/**
 * Where updates come from and what the last check found.
 *
 * The source ('remote' = the update server, 'local' = files from storage/local_updates) and the address of the server are
 * NOT editable in the admin: they are set in config.php, section 'updates' (keys 'source' and 'server_url').
 * The project is open source, so a fork or a company can point the shop to its own
 * server, but a stolen administrator account cannot redirect the updater. The address is still restricted (https only,
 * http only to this computer, no login, no query) and what the server serves is trusted only after its signature is
 * verified, never by the address alone. A wrong value in the configuration is reported, never silently replaced.
 */
class UpdateSettings
{
    public const PREFIX = 'updates.';
    public const SOURCE_REMOTE = 'remote';
    public const SOURCE_LOCAL = 'local';
    public const SOURCES = [self::SOURCE_REMOTE, self::SOURCE_LOCAL];
    public const DEFAULT_SERVER = 'https://corecommerce.website/remote';
    public const URL_MAX = 300;
    private const LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    public function __construct(private SettingsService $settings, private ?array $config = null)
    {
    }

    /** The value of the configuration, or null when the key is not set. */
    private function configured(string $key): mixed
    {
        if ($this->config !== null) {
            return $this->config[$key] ?? null;
        }

        return \CoreCommerce\Core\Application::getInstance()->getConfig('updates.' . $key);
    }

    /** The configured source; a missing value means 'remote', a wrong one is reported by configProblem(). */
    public function source(): string
    {
        $value = $this->configured('source');

        return in_array($value, self::SOURCES, true) ? $value : self::SOURCE_REMOTE;
    }

    /** The configured address without a closing slash (the default when none is set). */
    public function serverUrl(): string
    {
        $value = $this->configured('server_url');

        if (!is_string($value) || trim($value) === '') {
            return self::DEFAULT_SERVER;
        }

        return self::normalizeUrl($value) ?? trim($value);
    }

    public function usesDefaultServer(): bool
    {
        return $this->serverUrl() === self::DEFAULT_SERVER;
    }

    /** Translation key of what is wrong in the configuration, null when it is fine. */
    public function configProblem(): ?string
    {
        $source = $this->configured('source');

        if ($source !== null && $source !== '' && !in_array($source, self::SOURCES, true)) {
            return 'updates_error_config_source';
        }

        $url = $this->configured('server_url');

        if (is_string($url) && trim($url) !== '' && self::normalizeUrl($url) === null) {
            return 'updates_error_config_url';
        }

        return (new TrustedKeys($this->config !== null ? ($this->config['trusted_keys'] ?? []) : null))->problem();
    }

    /**
     * The address without a closing slash, or null when it is not acceptable.
     * Accepted: https://host[:port][/path]; http only for localhost / 127.0.0.1 / [::1].
     */
    public static function normalizeUrl(string $url): ?string
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > self::URL_MAX || preg_match('/[\s\x00-\x1F\x7F\\\\]/', $url)) {
            return null;
        }

        $parts = parse_url($url);

        if ($parts === false || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $loopback = in_array($host, self::LOOPBACK, true);

        if (!($scheme === 'https' || ($scheme === 'http' && $loopback))) {
            return null;
        }

        if (!$loopback && !preg_match('/^[a-z0-9]([a-z0-9.\-]*[a-z0-9])?$/', $host)) {
            return null;
        }

        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
            return null;
        }

        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        if ($path !== '' && (!preg_match('#^(/[A-Za-z0-9._~\-]+)+$#', $path) || str_contains($path, '..'))) {
            return null;
        }

        return $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path;
    }

    /** @return array{at:?string,status:?string,error:?string,available:?array<string,mixed>} at = UTC "Y-m-d H:i:s" */
    public function lastCheck(): array
    {
        $json = (string) $this->settings->get(self::PREFIX . 'available', '');
        $available = $json !== '' ? json_decode($json, true, 8) : null;
        $status = $this->settings->get(self::PREFIX . 'last_check_status');

        // a result of another source or address (the configuration was changed) describes nothing here
        if ($this->settings->get(self::PREFIX . 'checked_for') !== $this->fingerprint()) {
            return ['at' => null, 'status' => null, 'error' => null, 'available' => null];
        }

        return [
            'at' => $this->settings->get(self::PREFIX . 'last_check_at') ?: null,
            'status' => in_array($status, ['ok', 'error'], true) ? $status : null,
            'error' => $this->settings->get(self::PREFIX . 'last_check_error') ?: null,
            'available' => is_array($available) ? $available : null,
        ];
    }

    /** @param array<string,mixed>|null $available the newer release found (normalized), null = none */
    public function recordCheck(bool $ok, ?string $error, ?array $available): void
    {
        $this->settings->setMany([
            self::PREFIX . 'checked_for' => $this->fingerprint(),
            self::PREFIX . 'last_check_at' => gmdate('Y-m-d H:i:s'),
            self::PREFIX . 'last_check_status' => $ok ? 'ok' : 'error',
            self::PREFIX . 'last_check_error' => $ok ? null : $error,
            self::PREFIX . 'available' => $ok && $available !== null ? json_encode($available, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        ]);
    }

    /** What the results are bound to: the source and the address, so a changed configuration shows nothing old. */
    public function fingerprint(): string
    {
        return $this->source() . '|' . $this->serverUrl();
    }

    /**
     * The package that was downloaded and verified (see UpdatePreparer), null when there is none or it belongs to another
     * source or address.
     *
     * @return array<string,mixed>|null
     */
    public function prepared(): ?array
    {
        $json = (string) $this->settings->get(self::PREFIX . 'prepared', '');
        $data = $json !== '' ? json_decode($json, true, 8) : null;

        if (!is_array($data) || ($data['fingerprint'] ?? null) !== $this->fingerprint() || !is_string($data['version'] ?? null) || !is_string($data['file'] ?? null)) {
            return null;
        }

        return $data;
    }

    /** @param array<string,mixed> $prepared */
    public function savePrepared(array $prepared): void
    {
        $this->settings->setMany([self::PREFIX . 'prepared' => json_encode($prepared + ['fingerprint' => $this->fingerprint()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    /** After an update: the release that was found is installed now. */
    public function clearAvailable(): void
    {
        $this->settings->setMany([self::PREFIX . 'available' => null]);
    }

    public function clearPrepared(): void
    {
        $this->settings->setMany([self::PREFIX . 'prepared' => null]);
    }
}
