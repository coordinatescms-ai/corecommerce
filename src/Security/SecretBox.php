<?php

namespace App\Security;

/**
 * Encrypts a secret kept in the database (the SMTP password) with AES-256-GCM; the key is derived from APP_KEY.
 * A database dump alone does not reveal the secret. The stored text is "enc:v1:" + base64(iv . tag . ciphertext).
 */
final class SecretBox
{
    private const PREFIX = 'enc:v1:';
    private const CIPHER = 'aes-256-gcm';

    public function __construct(private string $appKey)
    {
    }

    public function available(): bool
    {
        return strlen($this->appKey) >= 16 && function_exists('openssl_encrypt') && in_array(self::CIPHER, openssl_get_cipher_methods(), true);
    }

    public function encrypt(string $plain): ?string
    {
        if (!$this->available()) {
            return null;
        }

        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $this->key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        return $cipher === false ? null : self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    /** null when the text is not ours, was changed, or APP_KEY is not the one it was encrypted with. */
    public function decrypt(string $stored): ?string
    {
        if (!$this->available() || !str_starts_with($stored, self::PREFIX)) {
            return null;
        }

        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);

        if ($raw === false || strlen($raw) < 29) {
            return null;
        }

        $plain = openssl_decrypt(substr($raw, 28), self::CIPHER, $this->key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return $plain === false ? null : $plain;
    }

    private function key(): string
    {
        return hash('sha256', 'corecommerce.secretbox|' . $this->appKey, true);
    }
}
