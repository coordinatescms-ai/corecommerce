<?php

namespace App\Services;

use CoreCommerce\Core\Database\Connection;

/**
 * Limits password guessing.
 *
 * Two independent limits are applied inside a sliding window:
 *  - per (email + IP): MAX_PER_ACCOUNT attempts, reset by a successful login;
 *  - per IP: MAX_PER_IP failed attempts, so one address cannot walk through many accounts.
 *
 * The attempt is recorded BEFORE the password is checked and removed afterwards on success.
 * That way parallel requests can never exceed the limit.
 * Only SHA-256 hashes of the email/IP are stored.
 */
class LoginThrottle
{
    public const WINDOW_SECONDS = 900;
    public const MAX_PER_ACCOUNT = 5;
    public const MAX_PER_IP = 30;

    /**
     * @return array{allowed: bool, retryAfter: int, ids: int[], accountKey: string}
     */
    public function hit(string $email, string $ip): array
    {
        $pdo = Connection::getInstance();
        $window = (int) self::WINDOW_SECONDS;

        $pdo->exec("DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL {$window} SECOND)");

        $accountKey = $this->key('account', strtolower(trim($email)) . '|' . $ip);
        $ipKey = $this->key('ip', $ip);

        $insert = $pdo->prepare('INSERT INTO login_attempts (throttle_key) VALUES (?)');

        $insert->execute([$accountKey]);
        $accountId = (int) $pdo->lastInsertId();

        $insert->execute([$ipKey]);
        $ipId = (int) $pdo->lastInsertId();

        $retryAfter = max(
            $this->overLimit($accountKey, self::MAX_PER_ACCOUNT),
            $this->overLimit($ipKey, self::MAX_PER_IP)
        );

        if ($retryAfter > 0) {
            // A blocked attempt does not extend the lockout.
            $this->forget([$accountId, $ipId]);

            return ['allowed' => false, 'retryAfter' => $retryAfter, 'ids' => [], 'accountKey' => $accountKey];
        }

        return ['allowed' => true, 'retryAfter' => 0, 'ids' => [$accountId, $ipId], 'accountKey' => $accountKey];
    }

    /**
     * Successful login: forgets the failures of this email+IP and this attempt itself.
     * Earlier failures of the IP stay, so a valid account cannot be used to reset the per-IP counter.
     *
     * @param array{ids: int[], accountKey: string} $attempt
     */
    public function succeed(array $attempt): void
    {
        $pdo = Connection::getInstance();

        $statement = $pdo->prepare('DELETE FROM login_attempts WHERE throttle_key = ?');
        $statement->execute([$attempt['accountKey']]);

        $this->forget($attempt['ids']);
    }

    /**
     * Seconds until the key is allowed again, or 0 if it is within the limit.
     * The counted attempt itself is already stored, so more than $max rows means "over the limit".
     */
    private function overLimit(string $key, int $max): int
    {
        $window = (int) self::WINDOW_SECONDS;

        $statement = Connection::getInstance()->prepare(
            "SELECT TIMESTAMPDIFF(SECOND, attempted_at, NOW()) FROM login_attempts
             WHERE throttle_key = ? AND attempted_at >= (NOW() - INTERVAL {$window} SECOND)
             ORDER BY attempted_at ASC, id ASC"
        );
        $statement->execute([$key]);

        $ages = array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
        $count = count($ages);

        if ($count <= $max) {
            return 0;
        }

        // The blocked attempt is dropped afterwards, so $max rows remain; the next attempt is allowed
        // once enough of the oldest ones have left the window.
        $mustExpire = $count - $max;

        return max(1, $window - $ages[$mustExpire - 1]);
    }

    private function forget(array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));

        if ($ids === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        Connection::getInstance()
            ->prepare("DELETE FROM login_attempts WHERE id IN ({$placeholders})")
            ->execute($ids);
    }

    private function key(string $scope, string $value): string
    {
        return hash('sha256', $scope . '|' . $value);
    }
}
