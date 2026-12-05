<?php

declare(strict_types=1);

namespace App\Licensing;

/**
 * A license token: what the license server gives a shop after it checked a key with Whop.
 *
 *   cc1.<payload, base64url JSON>.<signature, base64url>
 *
 * The signature (Ed25519) covers the fixed text PREFIX followed by the exact payload bytes, so a signature made for
 * something else (for example an update manifest) can never be accepted as a license. The payload says which product
 * (plugin slug) is licensed, for which domain, and until when updates are included:
 *
 *   {"v":1,"product":"stripe","domain":"shop.example.com","key":"<first 16 hex of sha256(license key)>",
 *    "issued_at":"2026-12-04","updates_until":"2027-12-04"}
 *
 * The shop checks the token offline; it never needs to ask the server again.
 */
final class LicenseToken
{
    public const PREFIX = "corecommerce-license-v1\n";
    public const MAX_LENGTH = 2048;

    /**
     * @param list<string> $trustedKeys raw 32-byte public keys
     * @return array{product:string,domain:string,key:string,issued_at:string,updates_until:string}
     * @throws \RuntimeException message = translation key
     */
    public static function verify(string $token, array $trustedKeys): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new \RuntimeException('license_error_sodium_missing');
        }

        $parts = explode('.', trim($token));

        if (strlen($token) > self::MAX_LENGTH || count($parts) !== 3 || $parts[0] !== 'cc1') {
            throw new \RuntimeException('license_error_bad_token');
        }

        $payload = self::decode($parts[1]);
        $signature = self::decode($parts[2]);

        if ($payload === null || $signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new \RuntimeException('license_error_bad_token');
        }

        $valid = false;

        foreach ($trustedKeys as $key) {
            if (strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && sodium_crypto_sign_verify_detached($signature, self::PREFIX . $payload, $key)) {
                $valid = true;
                break;
            }
        }

        if (!$valid) {
            throw new \RuntimeException('license_error_bad_token');
        }

        $data = json_decode($payload, true, 4);

        if (!is_array($data) || ($data['v'] ?? null) !== 1) {
            throw new \RuntimeException('license_error_bad_token');
        }

        $product = $data['product'] ?? null;
        $domain = $data['domain'] ?? null;
        $key = $data['key'] ?? null;

        if (
            !is_string($product) || !preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $product)
            || !is_string($domain) || $domain === '' || strlen($domain) > 255
            || !is_string($key) || !preg_match('/^[a-f0-9]{16}$/', $key)
            || !self::isDate($data['issued_at'] ?? null) || !self::isDate($data['updates_until'] ?? null)
        ) {
            throw new \RuntimeException('license_error_bad_token');
        }

        return ['product' => $product, 'domain' => $domain, 'key' => $key, 'issued_at' => $data['issued_at'], 'updates_until' => $data['updates_until']];
    }

    public static function isDate(mixed $value): bool
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }

        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y);
    }

    private static function decode(string $text): ?string
    {
        if ($text === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $text)) {
            return null;
        }

        $raw = base64_decode(strtr($text, '-_', '+/'), true);

        return $raw === false ? null : $raw;
    }
}
