<?php

namespace App\Delivery\Dto;

/** A printable waybill (label) as a file. Only a few safe types are accepted, so a plugin cannot make the admin panel serve a web page. */
final class LabelContent
{
    public const TYPES = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg'];
    public const MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(public readonly string $contentType, public readonly string $bytes)
    {
        if (!isset(self::TYPES[$contentType])) {
            throw new \InvalidArgumentException('Unsupported label type.');
        }

        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The label is empty or too large.');
        }
    }

    public function extension(): string
    {
        return self::TYPES[$this->contentType];
    }
}
