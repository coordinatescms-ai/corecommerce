<?php

namespace App\Payment\Contracts;

/**
 * A gateway setting. type: text | password (a secret: encrypted, never shown again, empty input keeps the old one) |
 * checkbox ("1" or "0") | select ($options: value => translation key).
 */
final class GatewaySettingField
{
    public const TYPES = ['text', 'password', 'checkbox', 'select'];

    /** @param array<string,string> $options */
    public function __construct(
        public readonly string $key,
        public readonly string $labelKey,
        public readonly string $type = 'text',
        public readonly bool $required = false,
        public readonly ?string $hintKey = null,
        public readonly int $maxLength = 255,
        public readonly array $options = [],
        public readonly string $default = ''
    ) {
        if (!preg_match('/^[a-z0-9_]{1,50}$/', $key) || !in_array($type, self::TYPES, true) || ($type === 'select' && $options === [])) {
            throw new \InvalidArgumentException('Invalid gateway setting field.');
        }
    }
}
