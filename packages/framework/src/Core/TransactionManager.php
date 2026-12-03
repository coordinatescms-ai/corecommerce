<?php

declare(strict_types=1);

namespace CoreCommerce\Core;

use CoreCommerce\Core\Database\Connection;
use PDO;
use PDOException;

class TransactionManager
{
    private static int $transactionLevel = 0;
    private static array $savepoints = [];

    public static function begin(): bool
    {
        $pdo = Connection::getInstance();

        if (self::$transactionLevel === 0) {
            try {
                $result = $pdo->beginTransaction();
                if ($result) {
                    self::$transactionLevel++;
                }
                return $result;
            } catch (PDOException $e) {
                throw new \RuntimeException('Failed to begin transaction: ' . $e->getMessage(), 0, $e);
            }
        } else {
            $savepointName = 'savepoint_' . self::$transactionLevel;
            try {
                $pdo->exec("SAVEPOINT {$savepointName}");
                self::$savepoints[self::$transactionLevel] = $savepointName;
                self::$transactionLevel++;
                return true;
            } catch (PDOException $e) {
                throw new \RuntimeException('Failed to create savepoint: ' . $e->getMessage());
            }
        }
    }

    public static function commit(): bool
    {
        if (self::$transactionLevel === 0) {
            throw new \RuntimeException('No active transaction to commit');
        }

        $pdo = Connection::getInstance();
        self::$transactionLevel--;

        if (self::$transactionLevel === 0) {
            try {
                $result = $pdo->commit();
                self::$savepoints = [];
                return $result;
            } catch (PDOException $e) {
                throw new \RuntimeException('Failed to commit transaction: ' . $e->getMessage(), 0, $e);
            }
        } else {
            $savepointName = self::$savepoints[self::$transactionLevel] ?? null;
            if ($savepointName) {
                try {
                    $pdo->exec("RELEASE SAVEPOINT {$savepointName}");
                    unset(self::$savepoints[self::$transactionLevel]);
                    return true;
                } catch (PDOException $e) {
                    throw new \RuntimeException('Failed to release savepoint: ' . $e->getMessage());
                }
            }
            return true;
        }
    }

    public static function rollback(): bool
    {
        if (self::$transactionLevel === 0) {
            throw new \RuntimeException('No active transaction to rollback');
        }

        $pdo = Connection::getInstance();
        self::$transactionLevel--;

        if (self::$transactionLevel === 0) {
            try {
                $result = $pdo->rollBack();
                self::$savepoints = [];
                return $result;
            } catch (PDOException $e) {
                throw new \RuntimeException('Failed to rollback transaction: ' . $e->getMessage());
            }
        } else {
            $savepointName = self::$savepoints[self::$transactionLevel] ?? null;
            if ($savepointName) {
                try {
                    $pdo->exec("ROLLBACK TO SAVEPOINT {$savepointName}");
                    unset(self::$savepoints[self::$transactionLevel]);
                    return true;
                } catch (PDOException $e) {
                    throw new \RuntimeException('Failed to rollback to savepoint: ' . $e->getMessage());
                }
            }
            return true;
        }
    }

    public static function getTransactionLevel(): int
    {
        return self::$transactionLevel;
    }

    public static function isInTransaction(): bool
    {
        return self::$transactionLevel > 0;
    }

    /**
     * Runs $callback in a transaction (a savepoint when one is already open). The outermost transaction is repeated, up to $attempts times,
     * when the database picks it as the victim of a deadlock or a lock wait timeout: nothing of the failed try is kept, so repeating is safe
     * as long as the callback only works with the database (do not send mail or call outside services inside it).
     */
    public static function transaction(callable $callback, int $attempts = 3): mixed
    {
        $outermost = self::$transactionLevel === 0;
        $attempt = 1;

        while (true) {
            self::begin();

            try {
                $result = $callback();
                self::commit();

                return $result;
            } catch (\Throwable $e) {
                try {
                    self::rollback();
                } catch (\Throwable $ignored) {
                    self::reset();
                }

                if (!$outermost || $attempt >= max(1, $attempts) || !self::isLockConflict($e)) {
                    throw $e;
                }

                $attempt++;
                usleep(random_int(20000, 60000) * ($attempt - 1));
            }
        }
    }

    /** MySQL 1213 (deadlock) and 1205 (lock wait timeout): the statement is worth repeating. */
    private static function isLockConflict(\Throwable $e): bool
    {
        for ($i = 0; $e !== null && $i < 5; $i++, $e = $e->getPrevious()) {
            if ($e instanceof PDOException) {
                $code = (int) ($e->errorInfo[1] ?? 0);

                if ($code === 1213 || $code === 1205 || ($e->errorInfo[0] ?? '') === '40001') {
                    return true;
                }
            }
        }

        return false;
    }

    public static function reset(): void
    {
        while (self::$transactionLevel > 0) {
            try {
                self::rollback();
            } catch (\Throwable $e) {
                self::$transactionLevel = 0;
                self::$savepoints = [];
                break;
            }
        }
    }
}
