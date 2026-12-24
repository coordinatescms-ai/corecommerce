<?php

declare(strict_types=1);

namespace App\Security;

/**
 * The address of the visitor, the one place that knows how to read it.
 *
 * Without TRUST_PROXY it is REMOTE_ADDR and nothing else (forwarding headers can be forged by anyone).
 * With TRUST_PROXY=true the forwarding header X-Forwarded-For is read only when the connection itself comes from a trusted proxy:
 * the list is TRUSTED_PROXIES (addresses or CIDR ranges, comma separated; "*" = every connection comes through the proxy);
 * when the list is empty, local and private addresses are trusted (a proxy on the same server or in the same network).
 * The header is read from the right: the first address that is not a trusted proxy is the visitor, so a forged
 * value that a visitor puts at the start of the header is never used.
 */
final class ClientIp
{
    private static ?self $current = null;

    /**
     * @param array<string,mixed> $server a copy of $_SERVER (so it can be tested)
     * @param list<string> $trustedProxies addresses, CIDR ranges or "*"
     */
    public function __construct(private array $server, private bool $trustProxy = false, private array $trustedProxies = [])
    {
    }

    /** Set once at start-up (src/Bootstrap/RequestSecurity.php) from config security.trust_proxy and security.trusted_proxies. */
    public static function configure(bool $trustProxy, array $trustedProxies): void
    {
        self::$current = new self($_SERVER, $trustProxy, array_values(array_filter(array_map('strval', $trustedProxies), static fn (string $v): bool => $v !== '')));
    }

    /** The visitor of the current request ('' in CLI or when unknown). */
    public static function current(): string
    {
        return (self::$current ?? new self($_SERVER))->address();
    }

    public function address(): string
    {
        $remote = $this->valid($this->server['REMOTE_ADDR'] ?? null);

        if ($remote === '' || !$this->trustProxy || !$this->isTrustedProxy($remote)) {
            return $remote;
        }

        $header = $this->server['HTTP_X_FORWARDED_FOR'] ?? $this->server['HTTP_X_REAL_IP'] ?? '';
        $chain = is_string($header) ? array_map('trim', explode(',', $header)) : [];
        $first = '';

        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $ip = $this->valid($chain[$i]);

            if ($ip === '') {
                // garbage in the chain: nothing to the left of it can be believed
                break;
            }

            $first = $ip;

            if (!$this->isTrustedProxy($ip)) {
                return $ip;
            }
        }

        return $first !== '' ? $first : $remote;
    }

    private function valid(mixed $value): string
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : '';
    }

    private function isTrustedProxy(string $ip): bool
    {
        if ($this->trustedProxies === []) {
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        foreach ($this->trustedProxies as $rule) {
            if ($rule === '*' || self::inRange($ip, $rule)) {
                return true;
            }
        }

        return false;
    }

    private static function inRange(string $ip, string $rule): bool
    {
        [$base, $bits] = array_pad(explode('/', $rule, 2), 2, null);
        $a = @inet_pton($ip);
        $b = @inet_pton((string) $base);

        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }

        $max = strlen($a) * 8;
        $bits = $bits === null ? $max : (ctype_digit($bits) ? min((int) $bits, $max) : -1);

        if ($bits < 0) {
            return false;
        }

        $bytes = intdiv($bits, 8);

        if ($bytes > 0 && substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }
}
