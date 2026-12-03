<?php

namespace App\Analytics;

use App\Support\CountryNames;

/**
 * CSV of one block of the Analytics page. UTF-8 with a BOM and ";" as the separator (what Excel opens correctly in the
 * European settings); numbers are plain (1234.50). Text that a spreadsheet could take for a formula is made harmless.
 */
final class AnalyticsExport
{
    public const SECTIONS = ['daily', 'statuses', 'products_revenue', 'products_quantity', 'categories', 'brands', 'countries', 'delivery', 'payment', 'stock'];

    /**
     * @param array<string,mixed> $report
     * @param array{total:int,rows:array<int,array<string,mixed>>} $stock
     * @param callable(string):string $t translator for a key
     * @return array<int,array<int,string|int|float>>|null rows, the header first; null for an unknown section
     */
    public static function rows(string $section, array $report, array $stock, callable $t, string $locale, string $currency): ?array
    {
        $none = $t('analytics_none');
        $money = $t('analytics_col_revenue') . ' (' . $currency . ')';

        return match ($section) {
            'daily' => array_merge(
                [[$t('analytics_col_date'), $money, $t('analytics_col_orders')] + ($report['previous_days'] !== null ? [3 => $t('analytics_col_prev_revenue'), 4 => $t('analytics_col_prev_orders'), 5 => $t('analytics_col_prev_date')] : [])],
                array_map(fn (array $d, int $i): array => [$d['date'], (float) $d['revenue'], $d['orders']] + ($report['previous_days'] !== null ? [3 => (float) ($report['previous_days'][$i]['revenue'] ?? 0), 4 => $report['previous_days'][$i]['orders'] ?? 0, 5 => $report['previous_days'][$i]['date'] ?? ''] : []), $report['days'], array_keys($report['days']))
            ),
            'statuses' => array_merge([[$t('analytics_col_status'), $t('analytics_col_orders')]], array_map(fn (array $r): array => [$t('order_status_' . $r['status']), $r['orders']], $report['statuses'])),
            'products_revenue', 'products_quantity' => array_merge(
                [[$t('analytics_col_product'), $t('analytics_col_sku'), $t('analytics_col_quantity'), $t('analytics_col_lines_sum') . ' (' . $currency . ')']],
                array_map(fn (array $r): array => [$r['name'], $r['sku'], $r['quantity'], (float) $r['revenue']], $report[$section])
            ),
            'categories', 'brands' => array_merge(
                [[$t($section === 'brands' ? 'analytics_col_brand' : 'analytics_col_category'), $t('analytics_col_quantity'), $t('analytics_col_lines_sum') . ' (' . $currency . ')']],
                array_map(fn (array $r): array => [$r['name'] ?? $t($section === 'brands' ? 'analytics_no_brand' : 'analytics_no_category'), $r['quantity'], (float) $r['revenue']], $report[$section])
            ),
            'countries', 'delivery', 'payment' => array_merge(
                [[$t($section === 'countries' ? 'analytics_col_country' : ($section === 'delivery' ? 'analytics_col_delivery' : 'analytics_col_payment')), $t('analytics_col_orders'), $money]],
                array_map(fn (array $r): array => [$r['other'] ? $t('analytics_other') : ($r['key'] === null ? $none : ($section === 'countries' ? CountryNames::name($r['key'], $locale) . ' (' . $r['key'] . ')' : $r['key'])), $r['orders'], (float) $r['revenue']], $report[$section])
            ),
            'stock' => array_merge(
                [[$t('analytics_col_product'), $t('analytics_col_sku'), $t('analytics_col_available'), $t('analytics_col_on_hand'), $t('analytics_col_reserved')]],
                array_map(fn (array $r): array => [$r['name'], $r['sku'], $r['available'], $r['on_hand'], $r['reserved']], $stock['rows'])
            ),
            default => null,
        };
    }

    /** @param array<int,array<int,string|int|float>> $rows */
    public static function csv(array $rows): string
    {
        $out = "\xEF\xBB\xBF";

        foreach ($rows as $row) {
            ksort($row);
            $out .= implode(';', array_map([self::class, 'cell'], $row)) . "\r\n";
        }

        return $out;
    }

    public static function cell(string|int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return number_format($value, 2, '.', '');
        }

        // text: a leading = + - @ (or a tab / carriage return) would be run as a formula by Excel and LibreOffice
        if ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) {
            $value = "'" . $value;
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }
}
