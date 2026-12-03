<?php

namespace App\Services;

/**
 * Media settings (read-only view): sizes of the three image copies, compression quality, watermark.
 * original = the "large" size: the stored photo is never larger than that.
 */
final class MediaSettings
{
    public const POSITIONS = ['top-left', 'top-right', 'center', 'bottom-left', 'bottom-right'];

    public const DEFAULTS = [
        'media.thumb_width' => '200',
        'media.thumb_height' => '200',
        'media.medium_width' => '800',
        'media.medium_height' => '800',
        'media.large_width' => '1600',
        'media.large_height' => '1600',
        'media.quality' => '82',
        'media.keep_proportions' => '1',
        'media.watermark_enabled' => '0',
        'media.watermark_position' => 'bottom-right',
        'media.watermark_logo' => null,
    ];

    public function __construct(
        public readonly int $thumbWidth,
        public readonly int $thumbHeight,
        public readonly int $mediumWidth,
        public readonly int $mediumHeight,
        public readonly int $largeWidth,
        public readonly int $largeHeight,
        public readonly int $quality,
        public readonly bool $keepProportions,
        public readonly bool $watermarkEnabled,
        public readonly string $watermarkPosition,
        public readonly ?string $watermarkLogo,
    ) {
    }

    /** @param array<string,?string> $stored raw rows of the settings table */
    public static function fromStored(array $stored): self
    {
        $get = fn (string $key): ?string => ($stored[$key] ?? null) !== null ? $stored[$key] : self::DEFAULTS[$key];
        $position = (string) $get('media.watermark_position');

        return new self(
            (int) $get('media.thumb_width'),
            (int) $get('media.thumb_height'),
            (int) $get('media.medium_width'),
            (int) $get('media.medium_height'),
            (int) $get('media.large_width'),
            (int) $get('media.large_height'),
            (int) $get('media.quality'),
            $get('media.keep_proportions') === '1',
            $get('media.watermark_enabled') === '1',
            in_array($position, self::POSITIONS, true) ? $position : 'bottom-right',
            $get('media.watermark_logo'),
        );
    }
}
