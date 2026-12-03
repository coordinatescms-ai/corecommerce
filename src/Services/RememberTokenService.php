<?php

namespace App\Services;

use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\Security\RememberStore;

/**
 * "Remember me" tokens in the database.
 *
 * The cookie holds "selector:validator" (random). Only the SHA-256 hash of the validator is stored,
 * so a leaked database cannot be used to log in. The selector is looked up by index and the
 * validator is compared in constant time. A token is not rotated on use, so parallel requests
 * of one browser can never invalidate each other.
 */
class RememberTokenService implements RememberStore
{
    public function issue(int $userId, int $ttlSeconds): string
    {
        $pdo = Connection::getInstance();
        $pdo->exec('DELETE FROM remember_tokens WHERE expires_at < NOW()');

        $selector = bin2hex(random_bytes(12));
        $validator = bin2hex(random_bytes(32));
        $ttl = max(60, $ttlSeconds);

        $statement = $pdo->prepare(
            "INSERT INTO remember_tokens (user_id, selector, token_hash, expires_at)
             VALUES (?, ?, ?, NOW() + INTERVAL {$ttl} SECOND)"
        );
        $statement->execute([$userId, $selector, hash('sha256', $validator)]);

        return $selector . ':' . $validator;
    }

    public function resolve(string $cookieValue): ?int
    {
        $parts = $this->parse($cookieValue);

        if ($parts === null) {
            return null;
        }

        [$selector, $validator] = $parts;

        $statement = Connection::getInstance()->prepare(
            'SELECT user_id, token_hash, expires_at > NOW() AS active FROM remember_tokens WHERE selector = ? LIMIT 1'
        );
        $statement->execute([$selector]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        if (!(int) $row['active'] || !hash_equals((string) $row['token_hash'], hash('sha256', $validator))) {
            // Expired or forged validator: the token is useless, remove it.
            $this->deleteSelector($selector);

            return null;
        }

        return (int) $row['user_id'];
    }

    public function revoke(string $cookieValue): void
    {
        $parts = $this->parse($cookieValue);

        if ($parts !== null) {
            $this->deleteSelector($parts[0]);
        }
    }

    /**
     * Logs the user out everywhere (for a future password change / "log out other devices").
     */
    public function revokeAll(int $userId): void
    {
        $statement = Connection::getInstance()->prepare('DELETE FROM remember_tokens WHERE user_id = ?');
        $statement->execute([$userId]);
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function parse(string $value): ?array
    {
        if (!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $value, $m)) {
            return null;
        }

        return [$m[1], $m[2]];
    }

    private function deleteSelector(string $selector): void
    {
        $statement = Connection::getInstance()->prepare('DELETE FROM remember_tokens WHERE selector = ?');
        $statement->execute([$selector]);
    }
}
