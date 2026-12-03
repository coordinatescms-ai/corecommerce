<?php

declare(strict_types=1);

namespace Modules\Mailer;

use App\Mail\MailMessage;
use App\Mail\MailTemplateCatalog;
use CoreCommerce\Core\Database\Connection;

/**
 * Letter texts edited in the admin panel (table mailer_templates, one row per kind of letter and language) and the HTML frame
 * around them (views/email/layout.twig). The text is plain: only the :values of the kind are replaced, nothing is executed.
 * Without a saved text the letter keeps the default text of the core; the frame is still applied to the kinds of MailTemplateCatalog.
 */
final class MailTemplates
{
    public const SUBJECT_MAX = 200;
    public const BODY_MAX = 10000;

    private static bool $ready = false;
    private ?\Twig\Environment $twig = null;

    public function ensure(): void
    {
        if (self::$ready) {
            return;
        }

        Connection::getInstance()->exec('CREATE TABLE IF NOT EXISTS ' . $this->table() . " (
            code VARCHAR(40) NOT NULL,
            locale VARCHAR(10) NOT NULL,
            subject VARCHAR(255) NOT NULL,
            body MEDIUMTEXT NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (code, locale)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
    }

    /** @return array{subject:string,body:string}|null the saved text, null = the default one is used */
    public function find(string $code, string $locale): ?array
    {
        $this->ensure();
        $stmt = Connection::getInstance()->prepare('SELECT subject, body FROM ' . $this->table() . ' WHERE code = ? AND locale = ?');
        $stmt->execute([$code, $locale]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array<string,array{subject:string,body:string}> locale => saved text of one kind */
    public function saved(string $code): array
    {
        $this->ensure();
        $stmt = Connection::getInstance()->prepare('SELECT locale, subject, body FROM ' . $this->table() . ' WHERE code = ?');
        $stmt->execute([$code]);
        $rows = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[$row['locale']] = ['subject' => $row['subject'], 'body' => $row['body']];
        }

        return $rows;
    }

    /**
     * Saves the texts of one kind. A language whose subject and text are both empty, or equal to the default, goes back to the default.
     *
     * @param array<string,string> $subjects locale => subject
     * @param array<string,string> $bodies locale => text
     * @param array<string,array{subject:string,body:string}> $defaults locale => default text
     * @param list<string> $locales the languages of the shop
     * @return array{saved:bool,errors:array<string,string>} errors are indexed "subject.<locale>" / "body.<locale>"
     */
    public function save(string $code, array $subjects, array $bodies, array $defaults, array $locales): array
    {
        $catalog = MailTemplateCatalog::all()[$code] ?? null;
        $errors = [];
        $rows = [];

        if ($catalog === null) {
            return ['saved' => false, 'errors' => ['code' => 'mailer_tpl_error_unknown']];
        }

        foreach ($locales as $locale) {
            $subject = self::oneLine(is_string($subjects[$locale] ?? null) ? $subjects[$locale] : '');
            $body = self::text(is_string($bodies[$locale] ?? null) ? $bodies[$locale] : '');
            $default = $defaults[$locale] ?? ['subject' => '', 'body' => ''];

            if (($subject === '' && $body === '') || ($subject === $default['subject'] && $body === self::text($default['body']))) {
                $rows[$locale] = null;

                continue;
            }

            if ($subject === '') {
                $errors['subject.' . $locale] = 'mailer_tpl_error_subject';
            } elseif (mb_strlen($subject) > self::SUBJECT_MAX) {
                $errors['subject.' . $locale] = 'mailer_tpl_error_subject_long';
            }

            if ($body === '') {
                $errors['body.' . $locale] = 'mailer_tpl_error_body';
            } elseif (mb_strlen($body) > self::BODY_MAX) {
                $errors['body.' . $locale] = 'mailer_tpl_error_body_long';
            } else {
                foreach ($catalog['required'] as $var) {
                    if (!preg_match('/:' . preg_quote($var, '/') . '(?![a-z_])/', $body)) {
                        $errors['body.' . $locale] = 'mailer_tpl_error_required';

                        break;
                    }
                }
            }

            $rows[$locale] = ['subject' => $subject, 'body' => $body];
        }

        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors];
        }

        $this->ensure();
        $pdo = Connection::getInstance();
        $pdo->beginTransaction();

        try {
            foreach ($rows as $locale => $row) {
                if ($row === null) {
                    $pdo->prepare('DELETE FROM ' . $this->table() . ' WHERE code = ? AND locale = ?')->execute([$code, $locale]);
                } else {
                    $pdo->prepare('INSERT INTO ' . $this->table() . ' (code, locale, subject, body) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE subject = VALUES(subject), body = VALUES(body)')
                        ->execute([$code, $locale, $row['subject'], $row['body']]);
                }
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }

        return ['saved' => true, 'errors' => []];
    }

    /** Back to the default texts of the core for every language. */
    public function reset(string $code): void
    {
        $this->ensure();
        Connection::getInstance()->prepare('DELETE FROM ' . $this->table() . ' WHERE code = ?')->execute([$code]);
    }

    /**
     * The letter as it is sent: the saved text of the current language (if any) put into the message, and the HTML frame.
     * A letter of an unknown kind, or one that already has HTML, is returned as it is.
     */
    public function apply(MailMessage $message, string $locale, string $store): MailMessage
    {
        if (!MailTemplateCatalog::has($message->template) || $message->html !== null) {
            return $message;
        }

        $subject = $message->subject;
        $text = $message->text;
        $saved = $this->find((string) $message->template, $locale);

        if ($saved !== null) {
            $subject = self::fill($saved['subject'], $message->vars);
            $text = self::fill($saved['body'], $message->vars);
        }

        return new MailMessage($message->to, $subject, $text, $this->html($subject, $text, $locale, $store), $message->only, $message->immediate, $message->template, $message->vars, $message->headers);
    }

    /** Puts the values into a text: only :name of the given values, in one pass (a value is never searched again). */
    public static function fill(string $text, array $vars): string
    {
        return (string) preg_replace_callback('/:([a-z_]+)/', static fn (array $m): string => array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : $m[0], $text);
    }

    public function html(string $subject, string $text, string $locale, string $store): string
    {
        $paragraphs = [];

        foreach (preg_split('/\n{2,}/', trim(str_replace("\r", '', $text))) ?: [] as $block) {
            $safe = htmlspecialchars($block, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safe = (string) preg_replace('~(https?://[^\s<]+)~', '<a href="$1" style="color:#2563eb;">$1</a>', $safe);
            $paragraphs[] = nl2br($safe, false);
        }

        return $this->twig()->render('layout.twig', ['subject' => $subject, 'store' => $store, 'lang' => preg_match('/^[a-z]{2}/', $locale) ? substr($locale, 0, 2) : 'en', 'paragraphs' => $paragraphs]);
    }

    private static function oneLine(string $value): string
    {
        return trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '');
    }

    private static function text(string $value): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? ''));
    }

    /** The frame has its own Twig, so it renders the same on the web and in the queue worker. */
    private function twig(): \Twig\Environment
    {
        return $this->twig ??= new \Twig\Environment(new \Twig\Loader\FilesystemLoader(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'email'), ['autoescape' => 'html', 'strict_variables' => true]);
    }

    private function table(): string
    {
        return Connection::getQuotedTableName('mailer_templates');
    }
}
