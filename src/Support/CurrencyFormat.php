<?php

namespace App\Support;

/**
 * How an amount of one currency is shown. Amounts are DECIMAL(12, 2) strings/numbers; nothing here changes a value.
 */
final class CurrencyFormat
{
    public const POSITIONS = ['before', 'after'];
    /** key => character. The keys are what forms and the database-independent code use; "" = no separator. */
    public const DECIMALS = ['dot' => '.', 'comma' => ','];
    public const MAX_DECIMALS = 2;
    public const THOUSANDS = ['space' => ' ', 'comma' => ',', 'dot' => '.', 'apostrophe' => "'", 'none' => ''];

    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly string $symbol,
        public readonly string $position = 'before',
        public readonly bool $space = false,
        public readonly string $decimal = '.',
        public readonly string $thousands = ',',
        public readonly int $decimals = 2,
    ) {
    }

    /** "1234.5" -> "$1,234.50" (a no-break space is used where a space is meant, so a price never wraps). */
    public function format(string|int|float $amount): string
    {
        $digits = max(0, min(self::MAX_DECIMALS, $this->decimals));
        $number = round((float) $amount, $digits);
        $text = number_format(abs($number), $digits, $this->decimal, str_replace(' ', "\u{A0}", $this->thousands));
        $gap = $this->space ? "\u{A0}" : '';
        $text = $this->position === 'after' ? $text . $gap . $this->symbol : $this->symbol . $gap . $text;

        return ($number < 0 ? '-' : '') . $text;
    }

    /** What the page script needs to format a price the same way. @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'symbol' => $this->symbol,
            'position' => $this->position,
            'space' => $this->space,
            'decimal' => $this->decimal,
            'thousands' => str_replace(' ', "\u{A0}", $this->thousands),
            'decimals' => $this->decimals,
        ];
    }

    public static function fallback(): self
    {
        return new self('USD', 'US Dollar', '$');
    }
}
