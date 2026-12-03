<?php

namespace App\Support;

/**
 * Phone masks set by the shop owner (Settings → General): "#" is one digit, every other character is shown as it is, for example "+38 (###) ###-##-##".
 * The browser (public/assets/js/phone-mask.js) formats the input with the same rules; the server checks the number again here.
 * Digits written in the mask (the "38" above) are fixed: they are put in by the field and are not asked from the buyer.
 */
final class PhoneMask
{
    /** Without a mask any phone of 7-15 digits is accepted. */
    private const FREE_PATTERN = '/^\+?[0-9 ()\-.]{5,30}$/';

    public static function hashes(string $mask): int
    {
        return substr_count($mask, '#');
    }

    /**
     * The digits the buyer gave for the "#" places; fixed digits of the mask are skipped when they are there.
     *
     * @return array{digits:string, extra:bool} extra: more digits than the mask has places for
     */
    public static function parse(string $mask, string $raw): array
    {
        $all = preg_replace('/\D+/', '', $raw) ?? '';
        $pos = 0;
        $length = strlen($all);
        $digits = '';
        $places = self::hashes($mask);

        foreach (str_split($mask) as $char) {
            if ($char === '#') {
                if ($pos < $length && strlen($digits) < $places) {
                    $digits .= $all[$pos++];
                }
            } elseif (ctype_digit($char) && $pos < $length && $all[$pos] === $char && strlen($digits) < $places) {
                $pos++;
            }
        }

        return ['digits' => $digits, 'extra' => $pos < $length];
    }

    /** "5012" -> "+38 (501) 2"; no digits -> the fixed beginning of the mask ("+38 ("). */
    public static function format(string $mask, string $digits): string
    {
        if ($digits === '') {
            $at = strpos($mask, '#');

            return $at === false ? $mask : substr($mask, 0, $at);
        }

        $out = '';
        $n = 0;
        $length = strlen($digits);

        foreach (str_split($mask) as $char) {
            if ($n >= $length) {
                break;
            }

            $out .= $char === '#' ? $digits[$n++] : $char;
        }

        return $out;
    }

    /** What the buyer typed -> the number in the shape of the mask, or null when it is not a complete number. Without a mask: loose check, the text as typed. */
    public static function normalize(string $raw, ?string $mask): ?string
    {
        $raw = trim($raw);

        if ($mask === null || self::hashes($mask) === 0) {
            $digits = strlen(preg_replace('/\D+/', '', $raw) ?? '');

            return preg_match(self::FREE_PATTERN, $raw) && $digits >= 7 && $digits <= 15 ? $raw : null;
        }

        if ($raw === '' || !preg_match('/^[0-9+ ()\-.]{1,60}$/', $raw)) {
            return null;
        }

        $parsed = self::parse($mask, $raw);

        return !$parsed['extra'] && strlen($parsed['digits']) === self::hashes($mask) ? self::format($mask, $parsed['digits']) : null;
    }
}
