<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Database;

use PDO;
use PDOException;

class Connection
{
    private static ?PDO $instance = null;
    private static array $config = [];

    public static function configure(array $config): void
    {
        self::$config = $config;
    }

    public static function getInstance(): PDO
    {
        if (self::$instance === null) {
            self::$instance = self::createConnection();
        }

        return self::$instance;
    }

    private static function createConnection(): PDO
    {
        if (empty(self::$config)) {
            throw new \RuntimeException('Database configuration not set. Call Connection::configure() first.');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            self::$config['host'],
            self::$config['port'],
            self::$config['database'],
            self::$config['charset']
        );

        try {
            $pdo = new PDO(
                $dsn,
                self::$config['username'],
                self::$config['password'],
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . self::$config['charset'] . " COLLATE " . self::$config['collation'],
                ]
            );

            return $pdo;
        } catch (PDOException $e) {
            throw new DatabaseConnectionException('Database connection failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public static function disconnect(): void
    {
        self::$instance = null;
    }

    public static function getTablePrefix(): string
    {
        return (string) (self::$config['prefix'] ?? '');
    }

    public static function getTableName(string $table): string
    {
        $prefix = self::getTablePrefix();
        return $prefix . $table;
    }

    public static function getQuotedTableName(string $table): string
    {
        return ColumnValidator::quoteIdentifier(self::getTableName($table));
    }
}
