<?php

namespace App\Social;

use CoreCommerce\Core\Database\Connection;

/** Links between shop accounts and provider accounts (table user_social_accounts). */
class SocialAccountRepository
{
    private function table(): string
    {
        return Connection::getQuotedTableName('user_social_accounts');
    }

    public function userIdFor(string $provider, string $providerUserId): ?int
    {
        $stmt = Connection::getInstance()->prepare('SELECT user_id FROM ' . $this->table() . ' WHERE provider = ? AND provider_user_id = ?');
        $stmt->execute([$provider, $providerUserId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function userHasProvider(int $userId, string $provider): bool
    {
        $stmt = Connection::getInstance()->prepare('SELECT 1 FROM ' . $this->table() . ' WHERE user_id = ? AND provider = ?');
        $stmt->execute([$userId, $provider]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return bool false when the link already exists (a parallel request made it first) */
    public function link(int $userId, string $provider, string $providerUserId, string $email): bool
    {
        $stmt = Connection::getInstance()->prepare('INSERT IGNORE INTO ' . $this->table() . ' (user_id, provider, provider_user_id, email) VALUES (?, ?, ?, ?)');
        $stmt->execute([$userId, $provider, $providerUserId, $email]);

        return $stmt->rowCount() === 1;
    }

    /** @return string[] providers linked to the user */
    public function providersOf(int $userId): array
    {
        $stmt = Connection::getInstance()->prepare('SELECT provider FROM ' . $this->table() . ' WHERE user_id = ? ORDER BY provider');
        $stmt->execute([$userId]);

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }
}
