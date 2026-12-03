<?php

namespace App\Services;

use App\Support\CurrencyFormat;
use CoreCommerce\Core\Database\Connection;

/**
 * Currencies of the shop and the one the shop works in (settings key general.currency).
 * Adding, editing and deleting currencies is CurrencyManagementService (System page); here they are read and the display format of the current one is edited.
 * Without the table (migration not applied yet) the shop keeps working in the built-in USD format.
 */
class CurrencyService
{
    public const SETTING = 'general.currency';
    public const DEFAULT_CODE = 'USD';

    /** @var array<string,CurrencyFormat>|null */
    private ?array $cache = null;

    public function __construct(private SettingsService $settings)
    {
    }

    /** @return array<string,array{format: CurrencyFormat, active: bool}> code => currency, by sort order */
    private function load(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $this->cache = [];

        try {
            $table = Connection::getQuotedTableName('currencies');
            $columns = 'code, name, symbol, symbol_position, symbol_space, decimal_separator, thousands_separator, is_active';

            try {
                $rows = Connection::getInstance()->query("SELECT {$columns}, decimals FROM {$table} ORDER BY sort_order, code")->fetchAll(\PDO::FETCH_ASSOC);
            } catch (\PDOException) {
                // The migration with "decimals" is not applied yet: the shop keeps working with two decimals.
                $rows = Connection::getInstance()->query("SELECT {$columns} FROM {$table} ORDER BY sort_order, code")->fetchAll(\PDO::FETCH_ASSOC);
            }
        } catch (\PDOException $e) {
            error_log('Currencies are not available: ' . $e->getMessage());
            $rows = [];
        }

        foreach ($rows as $row) {
            $this->cache[(string) $row['code']] = [
                'format' => new CurrencyFormat(
                    (string) $row['code'],
                    (string) $row['name'],
                    (string) $row['symbol'],
                    $row['symbol_position'] === 'after' ? 'after' : 'before',
                    (int) $row['symbol_space'] === 1,
                    (string) $row['decimal_separator'],
                    (string) $row['thousands_separator'],
                    max(0, min(CurrencyFormat::MAX_DECIMALS, (int) ($row['decimals'] ?? 2)))
                ),
                'active' => (int) $row['is_active'] === 1,
            ];
        }

        return $this->cache;
    }

    /** @return array<string,CurrencyFormat> every currency, code => format */
    public function all(): array
    {
        return array_map(fn (array $c): CurrencyFormat => $c['format'], $this->load());
    }

    /** @return array<string,CurrencyFormat> the currencies the shop may be switched to */
    public function active(): array
    {
        return array_map(fn (array $c): CurrencyFormat => $c['format'], array_filter($this->load(), fn (array $c): bool => $c['active']));
    }

    public function find(string $code): ?CurrencyFormat
    {
        return $this->load()[$code]['format'] ?? null;
    }

    /** Forgets what was read: call after the currencies table was changed. */
    public function refresh(): void
    {
        $this->cache = null;
    }

    public function currentCode(): string
    {
        $code = (string) $this->settings->get(self::SETTING, self::DEFAULT_CODE);

        return $this->find($code) !== null ? $code : (array_key_first($this->active()) ?? self::DEFAULT_CODE);
    }

    /** The currency the shop works in now. */
    public function current(): CurrencyFormat
    {
        return $this->find($this->currentCode()) ?? CurrencyFormat::fallback();
    }

    /**
     * Validates the display-format fields of a form. @return array<string,string> field => error key
     *
     * @param array $input raw $_POST
     * @return array{errors: array<string,string>, values: array{position: string, space: bool, decimal: string, thousands: string, decimals: int}}
     */
    public static function validateFormat(array $input): array
    {
        $errors = [];
        $position = is_string($input['currency_position'] ?? null) ? $input['currency_position'] : '';
        $decimal = is_string($input['currency_decimal'] ?? null) ? $input['currency_decimal'] : '';
        $thousands = is_string($input['currency_thousands'] ?? null) ? $input['currency_thousands'] : '';

        $decimals = 2;

        if (array_key_exists('currency_decimals', $input)) {
            $raw = is_string($input['currency_decimals']) ? $input['currency_decimals'] : '';

            if (!preg_match('/^[0-2]$/', $raw)) {
                $errors['currency_decimals'] = 'error_currency_format_invalid';
            } else {
                $decimals = (int) $raw;
            }
        }

        if (!in_array($position, CurrencyFormat::POSITIONS, true)) {
            $errors['currency_position'] = 'error_currency_format_invalid';
        }

        if (!isset(CurrencyFormat::DECIMALS[$decimal])) {
            $errors['currency_decimal'] = 'error_currency_format_invalid';
        }

        if (!isset(CurrencyFormat::THOUSANDS[$thousands])) {
            $errors['currency_thousands'] = 'error_currency_format_invalid';
        } elseif (!isset($errors['currency_decimal']) && CurrencyFormat::DECIMALS[$decimal] === CurrencyFormat::THOUSANDS[$thousands]) {
            $errors['currency_thousands'] = 'error_currency_separators_equal';
        }

        return [
            'errors' => $errors,
            'values' => [
                'position' => $position,
                'space' => ($input['currency_space'] ?? '') === '1',
                'decimal' => $decimal,
                'thousands' => $thousands,
                'decimals' => $decimals,
            ],
        ];
    }

    /** Saves the display format of a currency (values as returned by validateFormat). */
    public function updateFormat(string $code, string $position, bool $space, string $decimalKey, string $thousandsKey, ?int $decimals = null): void
    {
        $table = Connection::getQuotedTableName('currencies');
        $set = 'symbol_position = ?, symbol_space = ?, decimal_separator = ?, thousands_separator = ?';
        $args = [$position, $space ? 1 : 0, CurrencyFormat::DECIMALS[$decimalKey], CurrencyFormat::THOUSANDS[$thousandsKey]];

        if ($decimals !== null) {
            $set .= ', decimals = ?';
            $args[] = $decimals;
        }

        Connection::getInstance()->prepare("UPDATE {$table} SET {$set} WHERE code = ?")->execute([...$args, $code]);
        $this->cache = null;
    }

    /** The form key of a separator character ("," -> "comma"). */
    public static function thousandsKey(string $char): string
    {
        return (string) (array_search($char, CurrencyFormat::THOUSANDS, true) ?: 'none');
    }

    public static function decimalKey(string $char): string
    {
        return (string) (array_search($char, CurrencyFormat::DECIMALS, true) ?: 'dot');
    }
}
