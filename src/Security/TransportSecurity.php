<?php

namespace App\Security;

/**
 * What the current request tells about its connection: is it HTTPS, which host was asked for,
 * where an http:// request must be redirected. Works on a copy of $_SERVER so it can be tested.
 */
final class TransportSecurity
{
    private const LOCAL_SUFFIXES = ['.localhost', '.local', '.test', '.loc'];

    /** @param array<string,mixed> $server */
    public function __construct(private array $server, private bool $trustProxy = false)
    {
    }

    public function isSecure(): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));

        if ($https !== '' && $https !== 'off') {
            return true;
        }

        if ((int) ($this->server['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }

        // Behind a proxy that ends TLS the header is the only sign. It can be forged by a client, so it is trusted only when the owner said so (TRUST_PROXY=true).
        if ($this->trustProxy) {
            $proto = strtolower(trim(explode(',', (string) ($this->server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));

            return $proto === 'https';
        }

        return false;
    }

    /** Host name of the request (lower case, no port), or null when the Host header is missing or malformed. */
    public function host(): ?string
    {
        $host = strtolower(trim((string) ($this->server['HTTP_HOST'] ?? $this->server['SERVER_NAME'] ?? '')));

        if (preg_match('/^\[[0-9a-f:.]+\](?::\d{1,5})?$/', $host)) {
            return substr($host, 0, (int) strpos($host, ']') + 1);
        }

        if (!preg_match('/^([a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)*)(:\d{1,5})?$/', $host, $m)) {
            return null;
        }

        return $m[1];
    }

    /** localhost, an IP address or a typical development domain: HTTPS redirect and HSTS are not applied there. */
    public function isLocalHost(?string $host = null): bool
    {
        $host ??= $this->host();

        if ($host === null || $host === 'localhost' || str_starts_with($host, '[') || filter_var($host, FILTER_VALIDATE_IP)) {
            return true;
        }

        foreach (self::LOCAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where to send an http:// request, or null when no redirect is needed (already secure, CLI, local host, bad host).
     * The host comes from the configured site URL when there is one: the Host header of a request can be anything.
     */
    public function redirectUrl(?string $siteUrl = null): ?string
    {
        if ($this->isSecure()) {
            return null;
        }

        $host = null;

        if ($siteUrl !== null && ($parsed = parse_url($siteUrl)) !== false && isset($parsed['host'])) {
            $candidate = strtolower((string) $parsed['host']);
            $host = (new self(['HTTP_HOST' => $candidate]))->host();
        }

        $host ??= $this->host();

        if ($host === null || $this->isLocalHost($host)) {
            return null;
        }

        $uri = (string) ($this->server['REQUEST_URI'] ?? '/');

        if ($uri === '' || $uri[0] !== '/' || preg_match('/[\x00-\x1F\x7F\\\\]/', $uri)) {
            $uri = '/';
        }

        // "//host/x" would be read as a protocol-relative URL
        $uri = '/' . ltrim($uri, '/');

        return 'https://' . $host . $uri;
    }

    /** 301 keeps GET links working for search engines; for other methods 308 keeps the method and the body. */
    public function redirectStatus(): int
    {
        return in_array(strtoupper((string) ($this->server['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true) ? 301 : 308;
    }
}
