<?php

namespace App\Delivery\Contracts;

/** A carrier setting: type text|password (a password is never shown again; empty input keeps the old one). */
final class SettingField
{
    public function __construct(
        public readonly string $key,
        public readonly string $labelKey,
        public readonly string $type = 'text',
        public readonly bool $required = false,
        public readonly ?string $hintKey = null,
        public readonly int $maxLength = 255
    ) {
        if (!preg_match('/^[a-z0-9_]{1,50}$/', $key) || !in_array($type, ['text', 'password'], true)) {
            throw new \InvalidArgumentException('Invalid setting field.');
        }
    }
}
