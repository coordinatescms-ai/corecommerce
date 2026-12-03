<?php

namespace App\Support;

/**
 * Exact money arithmetic: amounts are integers in the smallest unit ("cents", 2 decimals), never floats.
 * The shop has no currency of its own (price columns are DECIMAL(12,2)).
 */
final class Money
{
    /** Largest amount that fits DECIMAL(12,2), in cents. */
    public const MAX_CENTS = 999999999999;

    /** What a price typed by a person may look like in a currency with $decimals digits after the separator (0..2). */
    public static function pattern(int $decimals, bool $signed = false): string
    {
        $decimals = max(0, min(2, $decimals));

        return '/^' . ($signed ? '[+-]?' : '') . '\d{1,10}' . ($decimals > 0 ? '(?:[.,]\d{1,' . $decimals . '})?' : '') . '$/';
    }

    /**
     * An amount as the shop shows it and as people write it: "₴ 6 589,00", "6 589,00" (no-break space), "6'589.00" -> "6589,00".
     * Currency signs and thousands separators (spaces of any kind, apostrophes) are dropped; the decimal sign (dot or comma) is left for the pattern and cents().
     */
    public static function clean(string $raw): string
    {
        return preg_replace('/[\s\x{00A0}\x{202F}\x{2009}\'\x{2019}\p{Sc}]+/u', '', trim($raw)) ?? '';
    }

    /** "12.5" / "12,50" / "-3" / "+3.1" -> cents. The caller has validated the format (digits, optional 1-2 decimals). */
    public static function cents(string $amount): int
    {
        $amount = str_replace(',', '.', trim($amount));
        $negative = str_starts_with($amount, '-');
        $amount = ltrim($amount, '+-');
        [$integer, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $cents = ((int) $integer) * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');

        return $negative ? -$cents : $cents;
    }

    /** cents -> "1234.50" (a dot, no thousands separator: the form accepted by SQL and by <input>). */
    public static function format(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return sprintf('%s%d.%02d', $sign, intdiv($cents, 100), $cents % 100);
    }
}
