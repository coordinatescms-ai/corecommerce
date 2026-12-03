<?php

namespace App\Support;

/** Well-known currencies: suggestions for the "add currency" form (any 3-letter code is still accepted). */
final class CurrencyCatalog
{
    /** @return array<string,array{name: string, symbol: string, position: string, space: bool, decimal: string, thousands: string, decimals: int}> keys of decimal/thousands as in CurrencyFormat */
    public static function all(): array
    {
        $c = static fn (string $name, string $symbol, string $position = 'before', bool $space = false, string $decimal = 'dot', string $thousands = 'comma', int $decimals = 2): array
            => ['name' => $name, 'symbol' => $symbol, 'position' => $position, 'space' => $space, 'decimal' => $decimal, 'thousands' => $thousands, 'decimals' => $decimals];

        return [
            'USD' => $c('US Dollar', '$'),
            'EUR' => $c('Euro', '€', 'after', true, 'comma', 'space'),
            'GBP' => $c('Pound Sterling', '£'),
            'UAH' => $c('Ukrainian Hryvnia', '₴', 'after', true, 'comma', 'space'),
            'PLN' => $c('Polish Zloty', 'zł', 'after', true, 'comma', 'space'),
            'CZK' => $c('Czech Koruna', 'Kč', 'after', true, 'comma', 'space'),
            'CHF' => $c('Swiss Franc', 'CHF', 'before', true, 'dot', 'apostrophe'),
            'SEK' => $c('Swedish Krona', 'kr', 'after', true, 'comma', 'space'),
            'NOK' => $c('Norwegian Krone', 'kr', 'after', true, 'comma', 'space'),
            'DKK' => $c('Danish Krone', 'kr.', 'after', true, 'comma', 'dot'),
            'HUF' => $c('Hungarian Forint', 'Ft', 'after', true, 'comma', 'space'),
            'RON' => $c('Romanian Leu', 'lei', 'after', true, 'comma', 'dot'),
            'BGN' => $c('Bulgarian Lev', 'лв.', 'after', true, 'comma', 'space'),
            'TRY' => $c('Turkish Lira', '₺'),
            'CAD' => $c('Canadian Dollar', 'CA$'),
            'AUD' => $c('Australian Dollar', 'A$'),
            'NZD' => $c('New Zealand Dollar', 'NZ$'),
            'JPY' => $c('Japanese Yen', '¥', 'before', false, 'dot', 'comma', 0),
            'CNY' => $c('Chinese Yuan', '¥'),
            'INR' => $c('Indian Rupee', '₹'),
            'KZT' => $c('Kazakhstani Tenge', '₸', 'after', true, 'comma', 'space'),
            'GEL' => $c('Georgian Lari', '₾', 'after', true, 'dot', 'comma'),
            'MDL' => $c('Moldovan Leu', 'L', 'after', true, 'comma', 'dot'),
            'ILS' => $c('Israeli Shekel', '₪'),
            'AED' => $c('UAE Dirham', 'AED', 'before', true),
            'BRL' => $c('Brazilian Real', 'R$', 'before', true, 'comma', 'dot'),
            'MXN' => $c('Mexican Peso', 'MX$'),
            'SGD' => $c('Singapore Dollar', 'S$'),
            'ZAR' => $c('South African Rand', 'R', 'before', true, 'dot', 'space'),
        ];
    }
}
