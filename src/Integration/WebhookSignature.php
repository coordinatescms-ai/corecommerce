<?php

declare(strict_types=1);

namespace App\Integration;

/** Helpers to check the signature of a call (HMAC over the raw body with a shared secret). All comparisons take the same time whatever the input. */
final class WebhookSignature
{
    public static function hmacHex(string $body, string $secret, string $algo = 'sha256'): string
    {
        return hash_hmac($algo, $body, $secret);
    }

    /** True when $given is the hex HMAC of the body ("sha256=" in front of it is allowed). */
    public static function verifyHex(string $body, string $secret, string $given, string $algo = 'sha256'): bool
    {
        if ($secret === '' || $given === '') {
            return false;
        }

        $given = preg_replace('/^' . preg_quote($algo, '/') . '=/i', '', trim($given)) ?? '';

        return hash_equals(self::hmacHex($body, $secret, $algo), strtolower($given));
    }

    /** True when $given is the base64 HMAC of the body. */
    public static function verifyBase64(string $body, string $secret, string $given, string $algo = 'sha256'): bool
    {
        if ($secret === '' || $given === '') {
            return false;
        }

        return hash_equals(base64_encode(hash_hmac($algo, $body, $secret, true)), trim($given));
    }

    /** Protection from replaying an old call: the timestamp of the call is no more than $tolerance seconds away from now. */
    public static function fresh(int $timestamp, int $tolerance = 300, ?int $now = null): bool
    {
        return abs(($now ?? time()) - $timestamp) <= $tolerance;
    }
}
