<?php

namespace App\Delivery\Contracts;

/**
 * A piece of the destination the buyer provides.
 * type: text | directory (chosen from a cached list of the carrier: $directory = kind, $dependsOn = field it depends on).
 * $labelOf: a text field that keeps the readable name of the chosen item of the directory field with that key ("city_name" for "city"):
 * checkout fills it by itself and does not show it as an input.
 */
final class DestinationField
{
    public function __construct(
        public readonly string $key,
        public readonly string $labelKey,
        public readonly string $type = 'text',
        public readonly bool $required = true,
        public readonly ?string $directory = null,
        public readonly ?string $dependsOn = null,
        public readonly int $maxLength = 255,
        public readonly ?string $labelOf = null
    ) {
        if (!preg_match('/^[a-z0-9_]{1,50}$/', $key) || !in_array($type, ['text', 'directory'], true) || ($labelOf !== null && !preg_match('/^[a-z0-9_]{1,50}$/', $labelOf))) {
            throw new \InvalidArgumentException('Invalid destination field.');
        }
    }
}
