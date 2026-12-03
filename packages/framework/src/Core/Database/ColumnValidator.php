<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Database;

class ColumnValidator
{
    private const ALLOWED_OPERATORS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE'];

    private static array $whitelists = [];

    public static function quoteIdentifier(string $identifier): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
            throw new \InvalidArgumentException('Invalid SQL identifier: ' . substr($identifier, 0, 64));
        }

        return '`' . $identifier . '`';
    }

    public static function assertColumn(string $table, string $column): string
    {
        if (self::hasWhitelist($table) && !self::validateColumn($table, $column)) {
            throw new \InvalidArgumentException(
                "Column '" . substr($column, 0, 64) . "' is not allowed for table '{$table}'"
            );
        }

        return self::quoteIdentifier($column);
    }

    public static function assertOperator(string $operator): string
    {
        $normalized = strtoupper(trim((string) preg_replace('/\s+/', ' ', $operator)));

        if (!in_array($normalized, self::ALLOWED_OPERATORS, true)) {
            throw new \InvalidArgumentException('Invalid SQL operator: ' . substr($operator, 0, 16));
        }

        return $normalized;
    }

    public static function registerWhitelist(string $table, array $columns): void
    {
        self::$whitelists[$table] = $columns;
    }

    public static function registerWhitelists(array $whitelists): void
    {
        foreach ($whitelists as $table => $columns) {
            self::registerWhitelist($table, $columns);
        }
    }

    public static function validateColumn(string $table, string $column): bool
    {
        if (!isset(self::$whitelists[$table])) {
            throw new \InvalidArgumentException("No whitelist registered for table: {$table}");
        }

        return in_array($column, self::$whitelists[$table], true);
    }

    public static function validateColumns(string $table, array $columns): bool
    {
        foreach ($columns as $column) {
            if (!self::validateColumn($table, $column)) {
                return false;
            }
        }

        return true;
    }

    public static function getValidColumns(string $table): array
    {
        if (!isset(self::$whitelists[$table])) {
            throw new \InvalidArgumentException("No whitelist registered for table: {$table}");
        }

        return self::$whitelists[$table];
    }

    public static function filterValidColumns(string $table, array $columns): array
    {
        if (!isset(self::$whitelists[$table])) {
            throw new \InvalidArgumentException("No whitelist registered for table: {$table}");
        }

        return array_intersect($columns, self::$whitelists[$table]);
    }

    public static function hasWhitelist(string $table): bool
    {
        return isset(self::$whitelists[$table]);
    }

    public static function clearWhitelist(string $table): void
    {
        unset(self::$whitelists[$table]);
    }

    public static function clearAllWhitelists(): void
    {
        self::$whitelists = [];
    }
}
