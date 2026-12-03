<?php

declare(strict_types=1);

namespace Modules\Mailer;

use App\Mail\MailMessage;
use App\Support\Queue\DatabaseQueue;
use CoreCommerce\Core\Database\Connection;

/**
 * The mail journal and queue of the module: table mailer_messages (created by itself on first use) plus one core queue job per letter.
 * The text of a letter (it can hold a password-reset link) is kept only until the letter is sent.
 */
final class MailQueue
{
    public const JOB = 'mailer.send';
    public const STATUSES = ['pending', 'sent', 'failed'];
    public const PER_PAGE = 25;
    public const KEEP_SENT_DAYS = 30;
    public const KEEP_FAILED_DAYS = 90;
    public const MAX_ATTEMPTS = 5;

    private static bool $ready = false;

    public function __construct(private DatabaseQueue $queue)
    {
    }

    /** Creates the table when it is not there yet (safe to call any time). */
    public function ensure(): void
    {
        if (self::$ready) {
            return;
        }

        $t = $this->table();
        Connection::getInstance()->exec("CREATE TABLE IF NOT EXISTS {$t} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            to_email VARCHAR(254) NOT NULL,
            subject VARCHAR(998) NOT NULL,
            body_text MEDIUMTEXT NULL,
            body_html MEDIUMTEXT NULL,
            only_source VARCHAR(16) NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            last_error VARCHAR(500) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            sent_at DATETIME NULL,
            PRIMARY KEY (id),
            KEY mailer_messages_status_index (status, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
    }

    /** Stores the letter and queues its sending. @return int the id of the journal row */
    public function enqueue(MailMessage $message): int
    {
        $this->ensure();
        $this->purge();
        $pdo = Connection::getInstance();
        $pdo->prepare('INSERT INTO ' . $this->table() . ' (to_email, subject, body_text, body_html, only_source) VALUES (?, ?, ?, ?, ?)')
            ->execute([$message->to, mb_substr($message->subject, 0, 998), $message->text, $message->html, $message->only]);
        $id = (int) $pdo->lastInsertId();
        $this->queue->push(self::JOB, ['id' => $id], 0, self::MAX_ATTEMPTS);

        return $id;
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        $this->ensure();
        $stmt = Connection::getInstance()->prepare('SELECT * FROM ' . $this->table() . ' WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public function markAttempt(int $id): void
    {
        $this->run('UPDATE ' . $this->table() . ' SET attempts = attempts + 1 WHERE id = ?', [$id]);
    }

    public function markSent(int $id): void
    {
        $this->run('UPDATE ' . $this->table() . " SET status = 'sent', sent_at = NOW(), last_error = NULL, body_text = NULL, body_html = NULL WHERE id = ?", [$id]);
    }

    public function markError(int $id, string $error, bool $final): void
    {
        $this->run('UPDATE ' . $this->table() . ' SET status = ?, last_error = ? WHERE id = ?', [$final ? 'failed' : 'pending', mb_substr($error, 0, 500), $id]);
    }

    /** A failed letter goes back to the queue. Only failed ones that still have their text. */
    public function retry(int $id): bool
    {
        $this->ensure();
        $stmt = Connection::getInstance()->prepare('UPDATE ' . $this->table() . " SET status = 'pending', attempts = 0, last_error = NULL WHERE id = ? AND status = 'failed' AND body_text IS NOT NULL");
        $stmt->execute([$id]);

        if ($stmt->rowCount() === 0) {
            return false;
        }

        $this->queue->push(self::JOB, ['id' => $id], 0, self::MAX_ATTEMPTS);

        return true;
    }

    public function delete(int $id): void
    {
        $this->run('DELETE FROM ' . $this->table() . ' WHERE id = ?', [$id]);
    }

    /** @return array{pending:int,sent:int,failed:int} */
    public function counts(): array
    {
        $this->ensure();
        $counts = ['pending' => 0, 'sent' => 0, 'failed' => 0];

        foreach (Connection::getInstance()->query('SELECT status, COUNT(*) FROM ' . $this->table() . ' GROUP BY status')->fetchAll(\PDO::FETCH_NUM) as [$status, $n]) {
            if (isset($counts[$status])) {
                $counts[$status] = (int) $n;
            }
        }

        return $counts;
    }

    /** @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int} */
    public function page(?string $status, int $page): array
    {
        $this->ensure();
        $status = in_array($status, self::STATUSES, true) ? $status : null;
        $pdo = Connection::getInstance();
        $where = $status === null ? '' : ' WHERE status = ' . $pdo->quote($status);
        $total = (int) $pdo->query('SELECT COUNT(*) FROM ' . $this->table() . $where)->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * self::PER_PAGE;
        $rows = $pdo->query('SELECT id, to_email, subject, status, attempts, last_error, created_at, sent_at, body_text IS NOT NULL AS has_body FROM ' . $this->table() . $where . ' ORDER BY id DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . $offset)->fetchAll(\PDO::FETCH_ASSOC);

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    private function purge(): void
    {
        $this->run('DELETE FROM ' . $this->table() . " WHERE (status = 'sent' AND created_at < DATE_SUB(NOW(), INTERVAL " . self::KEEP_SENT_DAYS . " DAY)) OR (status = 'failed' AND created_at < DATE_SUB(NOW(), INTERVAL " . self::KEEP_FAILED_DAYS . ' DAY)) LIMIT 500', []);
    }

    private function run(string $sql, array $params): void
    {
        $this->ensure();
        Connection::getInstance()->prepare($sql)->execute($params);
    }

    private function table(): string
    {
        return Connection::getQuotedTableName('mailer_messages');
    }
}
