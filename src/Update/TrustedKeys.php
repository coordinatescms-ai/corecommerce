<?php

namespace App\Update;

/**
 * Public keys (Ed25519) whose signature makes an update package trusted.
 *
 * BUILT_IN holds the key of the project's release server. A fork, or a company that runs its own update server, adds its
 * keys in config.php → 'updates' → 'trusted_keys' (a list of base64 public keys); no key can be added from the admin.
 * A key is the base64 of the 32 raw bytes printed by `php bin/release keygen`.
 */
final class TrustedKeys
{
    /** @var list<string> base64 public keys shipped with the core (the release maintainer puts the key here once) */
    public const BUILT_IN = ['ecdiweN3vRiIQ9LR2KjTooEb8uSw+dhu1h9y6lt2qgk='];

    /** @param list<mixed>|null $configured null = read config.php */
    public function __construct(private ?array $configured = null)
    {
    }

    /** @return list<string> raw 32-byte keys, wrong entries skipped */
    public function raw(): array
    {
        $keys = [];

        foreach ($this->encoded() as $encoded) {
            $raw = self::decode($encoded);

            if ($raw !== null) {
                $keys[$raw] = $raw;
            }
        }

        return array_values($keys);
    }

    /** Short ids of the trusted keys (for the page). @return list<string> */
    public function ids(): array
    {
        return array_map([self::class, 'id'], $this->raw());
    }

    /** Translation key of what is wrong in the configured keys, null when fine. */
    public function problem(): ?string
    {
        foreach ($this->configuredKeys() as $encoded) {
            if (self::decode($encoded) === null) {
                return 'updates_error_config_keys';
            }
        }

        return null;
    }

    public static function id(string $rawKey): string
    {
        return substr(hash('sha256', $rawKey), 0, 16);
    }

    /** @return string|null the 32 raw bytes of a base64 public key */
    public static function decode(mixed $encoded): ?string
    {
        if (!is_string($encoded) || !preg_match('#^[A-Za-z0-9+/]{43}=$#', $encoded)) {
            return null;
        }

        $raw = base64_decode($encoded, true);

        return $raw !== false && strlen($raw) === 32 ? $raw : null;
    }

    /** @return list<mixed> */
    private function configuredKeys(): array
    {
        $keys = $this->configured ?? \CoreCommerce\Core\Application::getInstance()->getConfig('updates.trusted_keys');

        return is_array($keys) ? array_values($keys) : [];
    }

    /** @return list<mixed> */
    private function encoded(): array
    {
        return array_merge(self::BUILT_IN, $this->configuredKeys());
    }
}
