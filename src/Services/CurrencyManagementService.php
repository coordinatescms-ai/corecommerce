<?php

namespace App\Services;

use App\Support\CurrencyFormat;
use CoreCommerce\Core\Database\Connection;

/**
 * Adding, editing and deleting currencies (System page). Which currency the shop works in is
 * CurrencySwitchService (Settings → General); here a currency only gets its name, symbol and display format.
 */
class CurrencyManagementService
{
    public const NAME_MAX = 100;
    public const SYMBOL_MAX = 10;

    public function __construct(private CurrencyService $currencies)
    {
    }

    /**
     * @return array<int,array{code: string, name: string, symbol: string, position: string, space: bool, decimal: string, thousands: string, decimals: int, is_active: bool, sort_order: int, current: bool, example: string}>
     */
    public function all(): array
    {
        $table = Connection::getQuotedTableName('currencies');
        $rows = Connection::getInstance()->query("SELECT code, name, symbol, symbol_position, symbol_space, decimal_separator, thousands_separator, decimals, is_active, sort_order FROM {$table} ORDER BY sort_order, code")->fetchAll(\PDO::FETCH_ASSOC);
        $current = $this->currencies->currentCode();
        $list = [];

        foreach ($rows as $row) {
            $format = new CurrencyFormat((string) $row['code'], (string) $row['name'], (string) $row['symbol'], $row['symbol_position'] === 'after' ? 'after' : 'before', (int) $row['symbol_space'] === 1, (string) $row['decimal_separator'], (string) $row['thousands_separator'], (int) $row['decimals']);
            $list[] = [
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'symbol' => (string) $row['symbol'],
                'position' => $format->position,
                'space' => $format->space,
                'decimal' => CurrencyService::decimalKey($format->decimal),
                'thousands' => CurrencyService::thousandsKey($format->thousands),
                'decimals' => $format->decimals,
                'is_active' => (int) $row['is_active'] === 1,
                'sort_order' => (int) $row['sort_order'],
                'current' => $row['code'] === $current,
                'example' => $format->format('1234.5'),
            ];
        }

        return $list;
    }

    /** @return array<string,mixed>|null */
    public function find(string $code): ?array
    {
        foreach ($this->all() as $currency) {
            if ($currency['code'] === $code) {
                return $currency;
            }
        }

        return null;
    }

    /** Values of the empty "add" form. */
    public function emptyValues(): array
    {
        return ['code' => '', 'name' => '', 'symbol' => '', 'position' => 'before', 'space' => false, 'decimal' => 'dot', 'thousands' => 'comma', 'decimals' => 2, 'is_active' => true];
    }

    /**
     * Creates a currency ($code = null) or updates the one with $code (the code itself never changes: orders refer to it).
     *
     * @param array $input raw $_POST: code, name, symbol, currency_position, currency_space, currency_decimal, currency_thousands, currency_decimals, is_active
     * @return array{saved: bool, errors: array<string,string>, params: array<string,array>, values: array}
     */
    public function save(?string $code, array $input): array
    {
        $errors = [];
        $params = [];
        $text = fn (string $name): string => is_string($input[$name] ?? null) ? trim(str_replace("\0", '', $input[$name])) : '';
        $format = CurrencyService::validateFormat($input);
        $errors += $format['errors'];
        $existing = $code !== null ? $this->find($code) : null;

        $values = [
            'code' => $code ?? strtoupper($text('code')),
            'name' => preg_replace('/\s+/u', ' ', $text('name')) ?? '',
            'symbol' => $text('symbol'),
            'position' => $format['values']['position'],
            'space' => $format['values']['space'],
            'decimal' => $format['values']['decimal'],
            'thousands' => $format['values']['thousands'],
            'decimals' => $format['values']['decimals'],
            'is_active' => ($input['is_active'] ?? '') === '1',
        ];

        if ($code !== null && $existing === null) {
            $errors['code'] = 'error_currency_not_found';
        } elseif ($code === null) {
            if (!preg_match('/^[A-Z]{3}$/', $values['code'])) {
                $errors['code'] = 'error_currency_code_invalid';
            } elseif ($this->find($values['code']) !== null) {
                $errors['code'] = 'error_currency_code_exists';
            }
        }

        if ($values['name'] === '') {
            $errors['name'] = 'error_currency_name_required';
        } elseif (mb_strlen($values['name']) > self::NAME_MAX) {
            $errors['name'] = 'error_currency_name_long';
            $params['name'] = ['max' => self::NAME_MAX];
        }

        if ($values['symbol'] === '' || mb_strlen($values['symbol']) > self::SYMBOL_MAX || preg_match('/[\x00-\x1F\x7F<>&"\']/u', $values['symbol'])) {
            $errors['symbol'] = 'error_currency_symbol_invalid';
            $params['symbol'] = ['max' => self::SYMBOL_MAX];
        }

        if ($existing !== null && !$values['is_active'] && $existing['current']) {
            $errors['is_active'] = 'error_currency_current_inactive';
        }

        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        $table = Connection::getQuotedTableName('currencies');
        $pdo = Connection::getInstance();
        $symbolPosition = $values['position'];
        $decimal = CurrencyFormat::DECIMALS[$values['decimal']];
        $thousands = CurrencyFormat::THOUSANDS[$values['thousands']];

        if ($existing === null) {
            $next = (int) $pdo->query("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM {$table}")->fetchColumn();
            $pdo->prepare("INSERT INTO {$table} (code, name, symbol, symbol_position, symbol_space, decimal_separator, thousands_separator, decimals, is_active, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$values['code'], $values['name'], $values['symbol'], $symbolPosition, $values['space'] ? 1 : 0, $decimal, $thousands, $values['decimals'], $values['is_active'] ? 1 : 0, $next]);
        } else {
            $pdo->prepare("UPDATE {$table} SET name = ?, symbol = ?, symbol_position = ?, symbol_space = ?, decimal_separator = ?, thousands_separator = ?, decimals = ?, is_active = ? WHERE code = ?")
                ->execute([$values['name'], $values['symbol'], $symbolPosition, $values['space'] ? 1 : 0, $decimal, $thousands, $values['decimals'], $values['is_active'] ? 1 : 0, $values['code']]);
        }

        $this->currencies->refresh();

        return ['saved' => true, 'errors' => [], 'params' => [], 'values' => $values];
    }

    /**
     * Deletes a currency that is not the shop currency and that no order or switch refers to.
     *
     * @return string|null error key, null when deleted
     */
    public function delete(string $code): ?string
    {
        $currency = $this->find($code);

        if ($currency === null) {
            return 'error_currency_not_found';
        }

        if ($currency['current']) {
            return 'error_currency_delete_current';
        }

        if ($this->isUsed($code)) {
            return 'error_currency_delete_used';
        }

        $table = Connection::getQuotedTableName('currencies');
        Connection::getInstance()->prepare("DELETE FROM {$table} WHERE code = ?")->execute([$code]);
        $this->currencies->refresh();

        return null;
    }

    private function isUsed(string $code): bool
    {
        $pdo = Connection::getInstance();
        $queries = [
            'SELECT COUNT(*) FROM ' . Connection::getQuotedTableName('orders') . ' WHERE currency = ?',
            'SELECT COUNT(*) FROM ' . Connection::getQuotedTableName('currency_switches') . ' WHERE from_code = ? OR to_code = ?',
        ];

        foreach ($queries as $sql) {
            try {
                $statement = $pdo->prepare($sql);
                $statement->execute(substr_count($sql, '?') === 2 ? [$code, $code] : [$code]);

                if ((int) $statement->fetchColumn() > 0) {
                    return true;
                }
            } catch (\PDOException $e) {
                // the table or column does not exist yet (migration not applied): nothing refers to the currency
                error_log($e->getMessage());
            }
        }

        return false;
    }
}
