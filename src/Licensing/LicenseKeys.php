<?php

declare(strict_types=1);

namespace App\Licensing;

use App\Update\TrustedKeys;

/**
 * Public keys that may sign license tokens. They are NOT the keys that sign updates: the license server holds a signing key
 * of its own, so a leak on that server can never be used to publish an update.
 *
 * BUILT_IN is filled once by the maintainer (the public half of the key made by tools/license-server/keygen.php).
 * More keys can be added in config.php: 'licenses' => ['trusted_keys' => ['<base64>', ...]].
 */
final class LicenseKeys
{
    /** @var list<string> base64 public keys shipped with the core */
    public const BUILT_IN = [
        'Ud3GKRcdEYn770q/lwJU8/Aa8ywoGrXdnorarI7U0+0=',
    ];

    /** @param list<mixed>|null $configured null = read config.php */
    public function __construct(private ?array $configured = null)
    {
    }

    /** @return list<string> raw 32-byte keys, wrong entries skipped */
    public function raw(): array
    {
        $encoded = $this->configured;

        if ($encoded === null) {
            $config = \CoreCommerce\Core\Application::getInstance()->getConfig('licenses.trusted_keys');
            $encoded = is_array($config) ? $config : [];
        }

        $keys = [];

        foreach (array_merge(self::BUILT_IN, array_values($encoded)) as $item) {
            $raw = TrustedKeys::decode($item);

            if ($raw !== null) {
                $keys[$raw] = $raw;
            }
        }

        return array_values($keys);
    }
}
