<?php

declare(strict_types=1);

namespace App\Import;

/**
 * What a spreadsheet program does to a CSV file, undone: the file is turned into plain UTF-8 text with "\n" line ends,
 * and the delimiter is found. Excel saves a CSV in the encoding of the computer (Windows-1251 on a Ukrainian PC) and
 * with the delimiter of its language (";" where the decimal sign is a comma), so the import must not insist on one form.
 */
final class CsvText
{
    public const DELIMITERS = [',', ';', "\t", '|'];

    /**
     * @return array{text: ?string, encoding: string, error: ?string} error = a translation key
     */
    public static function normalize(string $raw): array
    {
        // an Excel workbook (a ZIP) or another binary file renamed to .csv
        if (str_starts_with($raw, "PK\x03\x04") || str_starts_with($raw, "\xD0\xCF\x11\xE0")) {
            return ['text' => null, 'encoding' => '', 'error' => 'import_error_not_csv_excel'];
        }

        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $text = substr($raw, 3);
            $encoding = 'UTF-8';
        } elseif (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) {
            // "Unicode text" of Excel
            $little = str_starts_with($raw, "\xFF\xFE");
            $text = mb_convert_encoding(substr($raw, 2), 'UTF-8', $little ? 'UTF-16LE' : 'UTF-16BE');
            $encoding = $little ? 'UTF-16LE' : 'UTF-16BE';
        } elseif (mb_check_encoding($raw, 'UTF-8')) {
            $text = $raw;
            $encoding = 'UTF-8';
        } else {
            [$text, $encoding] = self::singleByte($raw);
        }

        if (str_contains($text, "\0")) {
            return ['text' => null, 'encoding' => $encoding, 'error' => 'import_error_not_csv_text'];
        }

        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return ['text' => $text, 'encoding' => $encoding, 'error' => null];
    }

    /**
     * The delimiter that appears most often in the first line outside quotes. A header of one column has none: a comma.
     */
    public static function delimiter(string $text): string
    {
        $counts = array_fill_keys(self::DELIMITERS, 0);
        $quoted = false;
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($char === '"') {
                $quoted = !$quoted;
            } elseif ($char === "\n" && !$quoted) {
                break;
            } elseif (!$quoted && isset($counts[$char])) {
                $counts[$char]++;
            }
        }

        arsort($counts);
        $best = (string) array_key_first($counts);

        return $counts[$best] > 0 ? $best : ',';
    }

    /**
     * Rows -> the text of a CSV file for download: UTF-8 with a BOM (so Excel reads the letters right), "\r\n" line ends.
     * A cell that starts with = + - @ or a control character would be run as a formula by a spreadsheet: a quote is put in front of it.
     * A number (also a negative one) is not touched.
     *
     * @param list<list<string>> $rows
     */
    public static function encode(array $rows, string $delimiter): string
    {
        $handle = fopen('php://temp', 'r+b');

        foreach ($rows as $row) {
            $cells = array_map(static function (string $cell): string {
                return $cell !== '' && !is_numeric($cell) && strpbrk($cell[0], "=+-@\t\r") !== false ? "'" . $cell : $cell;
            }, $row);
            fputcsv($handle, $cells, $delimiter, '"', '', "\r\n");
        }

        rewind($handle);
        $text = (string) stream_get_contents($handle);
        fclose($handle);

        return "\xEF\xBB\xBF" . $text;
    }

    /** Takes off the quote that encode() (or a person) put in front of a cell that a spreadsheet would run as a formula. */
    public static function decodeCell(string $cell): string
    {
        return strlen($cell) > 1 && $cell[0] === "'" && strpbrk($cell[1], "=+-@\t\r") !== false ? substr($cell, 1) : $cell;
    }

    /** "Old Price", "old-price", " SKU " -> "old_price", "old_price", "sku" */
    public static function columnName(string $name): string
    {
        $name = mb_strtolower(trim($name), 'UTF-8');

        return trim(preg_replace('/[\s\-]+/u', '_', $name) ?? $name, '_');
    }

    /**
     * Windows-1251 when the bytes read as Cyrillic letters (a Ukrainian, Russian or Bulgarian file), otherwise Windows-1252
     * (Western Europe: the German umlauts, French accents).
     *
     * @return array{0: string, 1: string} [text, encoding]
     */
    private static function singleByte(string $raw): array
    {
        $high = strlen($raw) - strlen(preg_replace('/[\x80-\xFF]/', '', $raw) ?? '');
        $cyrillic = mb_convert_encoding($raw, 'UTF-8', 'Windows-1251');
        $letters = (int) preg_match_all('/\p{Cyrillic}/u', $cyrillic);
        // an accented letter of a Western file stands alone between Latin letters ("Käse"); Cyrillic letters come in words
        $inRuns = (int) preg_match_all('/(?<=[\x80-\xFF])[\x80-\xFF]|[\x80-\xFF](?=[\x80-\xFF])/', $raw);

        if ($high > 0 && $letters >= $high * 0.6 && $inRuns >= $high * 0.5) {
            return [$cyrillic, 'Windows-1251'];
        }

        return [mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'), 'Windows-1252'];
    }
}
