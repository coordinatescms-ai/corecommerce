<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

use CoreCommerce\Core\Database\Connection;

/**
 * Marketing campaigns (table mailer_campaigns) and the list of who already got which one (mailer_campaign_recipients: one row per
 * campaign and subscriber, so a letter can never go twice to the same person, even after a crash). Both tables are created by themselves.
 * Statuses: draft, scheduled (waits for its time), sending, paused (too many failures in a row), finished, cancelled.
 * Times of scheduling are kept in UTC and shown in the time zone of the shop.
 */
final class Campaigns
{
    public const STATUSES = ['draft', 'scheduled', 'sending', 'paused', 'finished', 'cancelled'];
    public const NAME_MAX = 120;
    public const SUBJECT_MAX = 200;
    public const BODY_MAX = 10000;
    public const BODY_MAX_HTML = 50000;
    public const FORMATS = ['text', 'html'];
    public const MAX_FAIL_STREAK = 5;

    private static bool $ready = false;

    public function ensure(): void
    {
        if (self::$ready) {
            return;
        }

        $pdo = Connection::getInstance();
        $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(120) NOT NULL,
            subject VARCHAR(200) NOT NULL,
            body MEDIUMTEXT NOT NULL,
            format VARCHAR(6) NOT NULL DEFAULT 'text',
            locale VARCHAR(10) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'draft',
            scheduled_at DATETIME NULL,
            started_at DATETIME NULL,
            finished_at DATETIME NULL,
            last_subscriber_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            total INT UNSIGNED NOT NULL DEFAULT 0,
            sent INT UNSIGNED NOT NULL DEFAULT 0,
            failed INT UNSIGNED NOT NULL DEFAULT 0,
            fail_streak SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            last_error VARCHAR(300) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY mailer_campaigns_status (status, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->recipients() . " (
            campaign_id BIGINT UNSIGNED NOT NULL,
            subscriber_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'sending',
            sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (campaign_id, subscriber_id),
            KEY mailer_campaign_recipients_day (status, sent_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $has = $pdo->query('SHOW COLUMNS FROM ' . $this->table() . " LIKE 'format'")->fetch();

        if (!$has) {
            // a table made by step 7b: add the new column (safe to repeat, never inside a transaction)
            $pdo->exec('ALTER TABLE ' . $this->table() . " ADD COLUMN format VARCHAR(6) NOT NULL DEFAULT 'text' AFTER body");
        }

        self::$ready = true;
    }

    /**
     * @param array $input raw $_POST
     * @param list<string> $locales the languages of the shop
     * @return array{values:array<string,string>,errors:array<string,string>}
     */
    public function validate(array $input, array $locales): array
    {
        $text = fn (string $k, int $max): string => is_string($input[$k] ?? null) ? mb_substr(str_replace(["\r\n", "\r"], "\n", trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $input[$k]) ?? '')), 0, $max + 1) : '';
        $values = ['name' => $text('name', self::NAME_MAX), 'subject' => preg_replace('/\s+/', ' ', $text('subject', self::SUBJECT_MAX)) ?? '', 'body' => $text('body', self::BODY_MAX_HTML), 'format' => is_string($input['format'] ?? null) ? $input['format'] : 'text', 'locale' => is_string($input['locale'] ?? null) ? $input['locale'] : '', 'scheduled_at' => is_string($input['scheduled_at'] ?? null) ? trim($input['scheduled_at']) : ''];
        $errors = [];

        if ($values['name'] === '' || mb_strlen($values['name']) > self::NAME_MAX) {
            $errors['name'] = $values['name'] === '' ? 'newsletter_error_name' : 'newsletter_error_name_long';
        }

        if ($values['subject'] === '' || mb_strlen($values['subject']) > self::SUBJECT_MAX) {
            $errors['subject'] = $values['subject'] === '' ? 'newsletter_error_subject' : 'newsletter_error_subject_long';
        }

        if (!in_array($values['format'], self::FORMATS, true)) {
            $errors['format'] = 'newsletter_error_format';
            $values['format'] = 'text';
        }

        if ($values['body'] === '' || mb_strlen($values['body']) > ($values['format'] === 'html' ? self::BODY_MAX_HTML : self::BODY_MAX)) {
            $errors['body'] = $values['body'] === '' ? 'newsletter_error_body' : 'newsletter_error_body_long';
        }

        if ($values['locale'] !== '' && !in_array($values['locale'], $locales, true)) {
            $errors['locale'] = 'newsletter_error_locale';
        }

        if ($values['scheduled_at'] !== '' && self::toUtc($values['scheduled_at']) === null) {
            $errors['scheduled_at'] = 'newsletter_error_schedule';
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /** "2026-11-05T14:30" (shop time zone) => "2026-11-05 12:30:00" (UTC), null when it is not a date. */
    public static function toUtc(string $local): ?string
    {
        $d = \DateTime::createFromFormat('!Y-m-d\TH:i', $local);

        if ($d === false || $d->format('Y-m-d\TH:i') !== $local) {
            return null;
        }

        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function toLocal(?string $utc): string
    {
        if ($utc === null || $utc === '') {
            return '';
        }

        return (new \DateTime($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d\TH:i');
    }

    public function save(?int $id, array $values): int
    {
        $this->ensure();
        $pdo = Connection::getInstance();
        $when = $values['scheduled_at'] !== '' ? self::toUtc($values['scheduled_at']) : null;
        $args = [$values['name'], $values['subject'], $values['body'], $values['format'], $values['locale'], $when];

        if ($id === null) {
            $pdo->prepare('INSERT INTO ' . $this->table() . ' (name, subject, body, format, locale, scheduled_at) VALUES (?, ?, ?, ?, ?, ?)')->execute($args);

            return (int) $pdo->lastInsertId();
        }

        $pdo->prepare('UPDATE ' . $this->table() . " SET name = ?, subject = ?, body = ?, format = ?, locale = ?, scheduled_at = ? WHERE id = ? AND status = 'draft'")->execute(array_merge($args, [$id]));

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

    /** @return list<array<string,mixed>> */
    public function all(int $limit = 50): array
    {
        $this->ensure();

        return Connection::getInstance()->query('SELECT * FROM ' . $this->table() . ' ORDER BY id DESC LIMIT ' . max(1, $limit))->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function audience(string $locale): int
    {
        $subs = Connection::getQuotedTableName('mailer_subscribers');
        $sql = "SELECT COUNT(*) FROM {$subs} WHERE status = 'confirmed'" . ($locale !== '' ? ' AND locale = ?' : '');
        $stmt = Connection::getInstance()->prepare($sql);
        $stmt->execute($locale !== '' ? [$locale] : []);

        return (int) $stmt->fetchColumn();
    }

    /** draft -> scheduled / sending. @return string|null the new status, null when the campaign cannot be started */
    public function start(int $id, int $audience): ?string
    {
        $row = $this->find($id);

        if ($row === null || $row['status'] !== 'draft') {
            return null;
        }

        $future = $row['scheduled_at'] !== null && strtotime($row['scheduled_at'] . ' UTC') > time() + 30;
        $status = $future ? 'scheduled' : 'sending';
        Connection::getInstance()->prepare('UPDATE ' . $this->table() . " SET status = ?, total = ?, started_at = " . ($future ? 'NULL' : 'NOW()') . ", last_error = NULL, fail_streak = 0 WHERE id = ? AND status = 'draft'")->execute([$status, $audience, $id]);

        return $status;
    }

    /** Wakes a scheduled campaign whose time has come. */
    public function begin(int $id, int $audience): void
    {
        Connection::getInstance()->prepare('UPDATE ' . $this->table() . " SET status = 'sending', started_at = NOW(), total = ? WHERE id = ? AND status = 'scheduled'")->execute([$audience, $id]);
    }

    public function setStatus(int $id, string $to, array $from): bool
    {
        $this->ensure();
        $in = implode(',', array_fill(0, count($from), '?'));
        $stmt = Connection::getInstance()->prepare('UPDATE ' . $this->table() . ' SET status = ?' . (in_array($to, ['finished', 'cancelled'], true) ? ', finished_at = NOW()' : '') . ($to === 'sending' ? ', fail_streak = 0, last_error = NULL' : '') . " WHERE id = ? AND status IN ({$in})");
        $stmt->execute(array_merge([$to, $id], $from));

        return $stmt->rowCount() > 0;
    }

    public function delete(int $id): void
    {
        $this->ensure();
        $pdo = Connection::getInstance();
        $pdo->prepare('DELETE FROM ' . $this->table() . " WHERE id = ? AND status IN ('draft','finished','cancelled')")->execute([$id]);
        $pdo->prepare('DELETE FROM ' . $this->recipients() . ' WHERE campaign_id NOT IN (SELECT id FROM ' . $this->table() . ')')->execute();
    }

    /** Claims one subscriber for one campaign. false = already claimed (never send twice). */
    public function claim(int $campaignId, int $subscriberId): bool
    {
        $stmt = Connection::getInstance()->prepare('INSERT IGNORE INTO ' . $this->recipients() . ' (campaign_id, subscriber_id) VALUES (?, ?)');
        $stmt->execute([$campaignId, $subscriberId]);

        return $stmt->rowCount() === 1;
    }

    public function record(int $campaignId, int $subscriberId, bool $ok, string $error = ''): void
    {
        $pdo = Connection::getInstance();
        $pdo->prepare('UPDATE ' . $this->recipients() . ' SET status = ?, sent_at = NOW() WHERE campaign_id = ? AND subscriber_id = ?')->execute([$ok ? 'sent' : 'failed', $campaignId, $subscriberId]);
        $pdo->prepare('UPDATE ' . $this->table() . ' SET ' . ($ok ? 'sent = sent + 1, fail_streak = 0' : 'failed = failed + 1, fail_streak = fail_streak + 1, last_error = ?') . ', last_subscriber_id = GREATEST(last_subscriber_id, ?) WHERE id = ?')
            ->execute($ok ? [$subscriberId, $campaignId] : [mb_substr($error, 0, 300), $subscriberId, $campaignId]);
    }

    public function advance(int $campaignId, int $subscriberId): void
    {
        Connection::getInstance()->prepare('UPDATE ' . $this->table() . ' SET last_subscriber_id = GREATEST(last_subscriber_id, ?) WHERE id = ?')->execute([$subscriberId, $campaignId]);
    }

    /** Letters of all campaigns sent since the start of today (database time) - for the daily limit. */
    public function sentToday(): int
    {
        $this->ensure();

        return (int) Connection::getInstance()->query('SELECT COUNT(*) FROM ' . $this->recipients() . " WHERE status = 'sent' AND sent_at >= CURDATE()")->fetchColumn();
    }

    /** @return list<array{id:int,email:string,locale:string,token:string}> the next confirmed subscribers after $afterId */
    public function nextSubscribers(string $locale, int $afterId, int $limit): array
    {
        $subs = Connection::getQuotedTableName('mailer_subscribers');
        $stmt = Connection::getInstance()->prepare("SELECT id, email, locale, token FROM {$subs} WHERE status = 'confirmed' AND id > ?" . ($locale !== '' ? ' AND locale = ?' : '') . ' ORDER BY id LIMIT ' . max(1, $limit));
        $stmt->execute($locale !== '' ? [$afterId, $locale] : [$afterId]);

        return array_map(fn (array $r): array => ['id' => (int) $r['id'], 'email' => (string) $r['email'], 'locale' => (string) $r['locale'], 'token' => (string) $r['token']], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    private function table(): string
    {
        return Connection::getQuotedTableName('mailer_campaigns');
    }

    private function recipients(): string
    {
        return Connection::getQuotedTableName('mailer_campaign_recipients');
    }
}
