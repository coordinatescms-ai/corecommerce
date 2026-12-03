<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

use App\Mail\MailMessage;
use CoreCommerce\Core\Database\Connection;

/**
 * Subscribers of marketing letters (table mailer_subscribers, created by itself on first use).
 * Every row keeps the proof of consent: the address and time of the request, where it came from (source), and, after the
 * confirmation link was followed, the time and address of that too. Statuses: pending (not confirmed yet), confirmed, unsubscribed.
 * The token is random (256 bits) and is the only secret of the confirm and unsubscribe links.
 */
final class Subscribers
{
    /** bounced = the mail service says the address does not exist; complained = the person marked a letter as spam. Neither is ever mailed again. */
    public const STATUSES = ['pending', 'confirmed', 'unsubscribed', 'bounced', 'complained'];
    /** statuses that only an administrator can reset (by deleting the row) */
    public const BLOCKED = ['bounced', 'complained'];
    public const SOURCES = ['footer', 'checkout', 'register', 'profile', 'crm_import', 'admin'];
    public const PER_PAGE = 25;
    public const MAX_PER_IP_HOUR = 5;
    public const RESEND_SECONDS = 600;
    public const BATCH = 200;

    private static bool $ready = false;

    public function ensure(): void
    {
        if (self::$ready) {
            return;
        }

        $pdo = Connection::getInstance();
        $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            email VARCHAR(190) NOT NULL,
            locale VARCHAR(10) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'pending',
            token CHAR(43) NOT NULL,
            source VARCHAR(30) NOT NULL DEFAULT '',
            consent_ip VARCHAR(45) NULL,
            consent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            confirmed_at DATETIME NULL,
            confirm_ip VARCHAR(45) NULL,
            unsubscribed_at DATETIME NULL,
            mail_requested_at DATETIME NULL,
            status_reason VARCHAR(190) NULL,
            status_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY mailer_subscribers_email (email),
            UNIQUE KEY mailer_subscribers_token (token),
            KEY mailer_subscribers_status (status, id),
            KEY mailer_subscribers_ip (consent_ip, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $have = array_column($pdo->query('SHOW COLUMNS FROM ' . $this->table())->fetchAll(\PDO::FETCH_ASSOC), 'Field');

        if (!in_array('status_reason', $have, true)) {
            // a table made by step 7a: add the columns of the bounce/complaint handling (safe to repeat, never inside a transaction)
            $pdo->exec('ALTER TABLE ' . $this->table() . ' ADD COLUMN status_reason VARCHAR(190) NULL AFTER mail_requested_at, ADD COLUMN status_at DATETIME NULL AFTER status_reason');
        }

        self::$ready = true;
    }

    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function validToken(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1;
    }

    /**
     * A person (or a form) asks to be subscribed.
     *
     * @return array{result:string,id:int} result: invalid | throttled | already (confirmed, nothing to do) | wait (a letter was sent a moment ago)
     *         | pending (the confirmation letter must be sent) | confirmed (double opt-in is off)
     */
    public function request(string $email, string $locale, string $source, string $ip, bool $doubleOptIn): array
    {
        $this->ensure();
        $email = strtolower(trim($email));

        if (strlen($email) > 190 || !MailMessage::isValidRecipient($email)) {
            return ['result' => 'invalid', 'id' => 0];
        }

        $source = in_array($source, self::SOURCES, true) ? $source : '';
        $ip = $this->cleanIp($ip);
        $pdo = Connection::getInstance();
        $row = $this->findByEmail($email);

        if ($row !== null && (in_array($row['status'], self::BLOCKED, true) || $row['status'] === 'confirmed')) {
            return ['result' => 'already', 'id' => (int) $row['id']];
        }

        if ($row !== null && $row['status'] === 'pending' && $row['mail_requested_at'] !== null && time() - strtotime((string) $row['mail_requested_at']) < self::RESEND_SECONDS) {
            return ['result' => 'wait', 'id' => (int) $row['id']];
        }

        if ($ip !== null) {
            $count = $pdo->prepare('SELECT COUNT(*) FROM ' . $this->table() . ' WHERE consent_ip = ? AND consent_at > (NOW() - INTERVAL 1 HOUR)');
            $count->execute([$ip]);

            if ((int) $count->fetchColumn() >= self::MAX_PER_IP_HOUR) {
                return ['result' => 'throttled', 'id' => 0];
            }
        }

        $confirmed = !$doubleOptIn;
        $status = $confirmed ? 'confirmed' : 'pending';

        if ($row === null) {
            $pdo->prepare('INSERT INTO ' . $this->table() . ' (email, locale, status, token, source, consent_ip, consent_at, confirmed_at, mail_requested_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), ' . ($confirmed ? 'NOW()' : 'NULL') . ', ' . ($confirmed ? 'NULL' : 'NOW()') . ')')
                ->execute([$email, mb_substr($locale, 0, 10), $status, self::newToken(), $source, $ip]);
            $id = (int) $pdo->lastInsertId();
        } else {
            // pending again or unsubscribed earlier: a new request, the old proof is replaced by the new one
            $pdo->prepare('UPDATE ' . $this->table() . ' SET locale = ?, status = ?, source = ?, consent_ip = ?, consent_at = NOW(), confirmed_at = ' . ($confirmed ? 'NOW()' : 'NULL') . ', confirm_ip = NULL, unsubscribed_at = NULL, mail_requested_at = ' . ($confirmed ? 'NULL' : 'NOW()') . ' WHERE id = ?')
                ->execute([mb_substr($locale, 0, 10), $status, $source, $ip, (int) $row['id']]);
            $id = (int) $row['id'];
        }

        if ($confirmed) {
            $this->syncUser($email, true);
        }

        return ['result' => $confirmed ? 'confirmed' : 'pending', 'id' => $id];
    }

    /** Adds an address that an earlier consent of the shop (users.marketing_opt_in) covers, as pending: it gets a request to confirm. No IP: none is known. */
    public function addForReconfirm(string $email, string $locale): int
    {
        $this->ensure();
        $email = strtolower(trim($email));

        if (strlen($email) > 190 || !MailMessage::isValidRecipient($email) || $this->findByEmail($email) !== null) {
            return 0;
        }

        Connection::getInstance()->prepare('INSERT INTO ' . $this->table() . " (email, locale, status, token, source, consent_ip, consent_at) VALUES (?, ?, 'pending', ?, 'crm_import', NULL, NOW())")
            ->execute([$email, mb_substr($locale, 0, 10), self::newToken()]);

        return (int) Connection::getInstance()->lastInsertId();
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        $this->ensure();
        $stmt = Connection::getInstance()->prepare('SELECT * FROM ' . $this->table() . ' WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findByToken(string $token): ?array
    {
        if (!self::validToken($token)) {
            return null;
        }

        $this->ensure();
        $stmt = Connection::getInstance()->prepare('SELECT * FROM ' . $this->table() . ' WHERE token = ?');
        $stmt->execute([$token]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** The owner followed the confirmation link. Only a pending request can be confirmed (an unsubscribed address needs a new request). */
    public function confirm(string $token, string $ip): bool
    {
        $row = $this->findByToken($token);

        if ($row === null || $row['status'] === 'unsubscribed' || in_array($row['status'], self::BLOCKED, true)) {
            return false;
        }

        if ($row['status'] === 'pending') {
            Connection::getInstance()->prepare('UPDATE ' . $this->table() . " SET status = 'confirmed', confirmed_at = NOW(), confirm_ip = ? WHERE id = ? AND status = 'pending'")
                ->execute([$this->cleanIp($ip), (int) $row['id']]);
            $this->syncUser((string) $row['email'], true);
        }

        return true;
    }

    public function unsubscribe(string $token): bool
    {
        $row = $this->findByToken($token);

        if ($row === null) {
            return false;
        }

        if ($row['status'] !== 'unsubscribed' && !in_array($row['status'], self::BLOCKED, true)) {
            Connection::getInstance()->prepare('UPDATE ' . $this->table() . " SET status = 'unsubscribed', unsubscribed_at = NOW() WHERE id = ?")->execute([(int) $row['id']]);
            $this->syncUser((string) $row['email'], false);
        }

        return true;
    }

    /** The customer unticked the box in the profile: no token needed, the account is signed in. */
    public function unsubscribeEmail(string $email): void
    {
        $row = $this->findByEmail(strtolower(trim($email)));

        if ($row !== null && $row['status'] !== 'unsubscribed') {
            $this->unsubscribe((string) $row['token']);
        }
    }

    /**
     * A mail service reported something about an address (bounce, spam complaint, unsubscribe from its own link).
     * An address that is not in the list is ignored. A complaint is the strongest: it is never replaced by a weaker word.
     *
     * @param string $action bounced | complained | unsubscribed
     * @return bool true when a subscriber was changed
     */
    public function markFromEvent(string $email, string $action, string $reason): bool
    {
        $this->ensure();
        $row = $this->findByEmail(strtolower(trim($email)));

        if ($row === null || !in_array($action, ['bounced', 'complained', 'unsubscribed'], true) || $row['status'] === $action || $row['status'] === 'complained') {
            return false;
        }

        if ($action === 'unsubscribed' && ($row['status'] === 'unsubscribed' || in_array($row['status'], self::BLOCKED, true))) {
            return false;
        }

        Connection::getInstance()->prepare('UPDATE ' . $this->table() . ' SET status = ?, status_reason = ?, status_at = NOW()' . ($action === 'unsubscribed' ? ', unsubscribed_at = NOW()' : '') . ' WHERE id = ?')
            ->execute([$action, mb_substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $reason) ?? '', 0, 190), (int) $row['id']]);

        $this->syncUser((string) $row['email'], false);   // the old consent of the account must not outlive it

        return true;
    }

    public function markMailRequested(int $id): void
    {
        Connection::getInstance()->prepare('UPDATE ' . $this->table() . ' SET mail_requested_at = NOW() WHERE id = ?')->execute([$id]);
    }

    public function delete(int $id): void
    {
        $this->ensure();
        Connection::getInstance()->prepare('DELETE FROM ' . $this->table() . ' WHERE id = ?')->execute([$id]);
    }

    /** @return array{pending:int,confirmed:int,unsubscribed:int} */
    public function counts(): array
    {
        $this->ensure();
        $counts = array_fill_keys(self::STATUSES, 0);

        foreach (Connection::getInstance()->query('SELECT status, COUNT(*) c FROM ' . $this->table() . ' GROUP BY status')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if (isset($counts[$r['status']])) {
                $counts[$r['status']] = (int) $r['c'];
            }
        }

        return $counts;
    }

    /** @return array{rows:list<array<string,mixed>>,page:int,pages:int,total:int} */
    public function page(string $search, string $status, int $page): array
    {
        $this->ensure();
        [$where, $args] = $this->filter($search, $status);
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM ' . $this->table() . $where);
        $stmt->execute($args);
        $total = (int) $stmt->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $stmt = $pdo->prepare('SELECT id, email, locale, status, source, consent_ip, consent_at, confirmed_at, unsubscribed_at, status_reason, status_at FROM ' . $this->table() . $where . ' ORDER BY id DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE));
        $stmt->execute($args);

        return ['rows' => $stmt->fetchAll(\PDO::FETCH_ASSOC), 'page' => $page, 'pages' => $pages, 'total' => $total];
    }

    /** @return \Generator<array<string,mixed>> for the CSV export (read in pieces: a big list does not fill the memory) */
    public function export(string $search, string $status): \Generator
    {
        $this->ensure();
        [$where, $args] = $this->filter($search, $status);
        $last = 0;

        do {
            $stmt = Connection::getInstance()->prepare('SELECT email, locale, status, source, consent_ip, consent_at, confirmed_at, confirm_ip, unsubscribed_at, status_reason, status_at, id FROM ' . $this->table() . ($where === '' ? ' WHERE ' : $where . ' AND ') . 'id > ? ORDER BY id LIMIT 500');
            $stmt->execute(array_merge($args, [$last]));
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $last = (int) $row['id'];
                unset($row['id']);
                yield $row;
            }
        } while (count($rows) === 500);
    }

    /**
     * Customers who agreed in the old way (users.marketing_opt_in = 1) and are not in the list yet.
     *
     * @return list<array{email:string,locale:string}>
     */
    public function crmCandidates(int $limit): array
    {
        $this->ensure();
        $users = Connection::getQuotedTableName('users');
        $stmt = Connection::getInstance()->prepare("SELECT u.email FROM {$users} u LEFT JOIN " . $this->table() . ' s ON s.email = LOWER(u.email) WHERE u.marketing_opt_in = 1 AND u.is_blocked = 0 AND s.id IS NULL ORDER BY u.id LIMIT ' . max(1, $limit));
        $stmt->execute();

        return array_map(fn (array $r): array => ['email' => (string) $r['email'], 'locale' => ''], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function crmCandidateCount(): int
    {
        $this->ensure();
        $users = Connection::getQuotedTableName('users');

        return (int) Connection::getInstance()->query("SELECT COUNT(*) FROM {$users} u LEFT JOIN " . $this->table() . ' s ON s.email = LOWER(u.email) WHERE u.marketing_opt_in = 1 AND u.is_blocked = 0 AND s.id IS NULL')->fetchColumn();
    }

    private function findByEmail(string $email): ?array
    {
        $stmt = Connection::getInstance()->prepare('SELECT * FROM ' . $this->table() . ' WHERE email = ?');
        $stmt->execute([$email]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array{0:string,1:list<string>} */
    private function filter(string $search, string $status): array
    {
        $where = [];
        $args = [];

        if (in_array($status, self::STATUSES, true)) {
            $where[] = 'status = ?';
            $args[] = $status;
        }

        $search = trim($search);

        if ($search !== '') {
            $where[] = 'email LIKE ?';
            $args[] = '%' . addcslashes(mb_substr($search, 0, 100), '%_\\') . '%';
        }

        return [$where === [] ? '' : ' WHERE ' . implode(' AND ', $where), $args];
    }

    /** The old consent of the customer account follows the new list. */
    private function syncUser(string $email, bool $optIn): void
    {
        try {
            $users = Connection::getQuotedTableName('users');
            Connection::getInstance()->prepare("UPDATE {$users} SET marketing_opt_in = ? WHERE LOWER(email) = ?")->execute([$optIn ? 1 : 0, strtolower($email)]);
        } catch (\Throwable $e) {
            error_log('Marketing consent was not copied to the account: ' . $e->getMessage());
        }
    }

    private function cleanIp(string $ip): ?string
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    private function table(): string
    {
        return Connection::getQuotedTableName('mailer_subscribers');
    }
}
