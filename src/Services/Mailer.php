<?php

namespace App\Services;

use App\Mail\MailMessage;
use App\Mail\MailTransportRegistry;

/**
 * Sends e-mail. Use it everywhere mail is sent (password reset, order confirmations ...):
 *
 *     $result = $mailer->send('buyer@example.com', 'Subject', 'Plain text', '<p>Optional HTML</p>');
 *     if (!$result['ok']) { error_log($result['error']); }
 *
 * The letter goes through the active transport of MailTransportRegistry: the built-in one (PHPMailer, SMTP or log file;
 * settings of the database, else .env) or one added by a module. It never throws for a delivery problem:
 * the answer says what happened and which settings were used.
 */
class Mailer
{
    public function __construct(private MailTransportRegistry $transports)
    {
    }

    /**
     * @param string|null $only null = normal rule (database, else .env); 'database' or 'env' = exactly that place
     * @param bool $immediate true = never queue the letter (a test must show the real result)
     * @param array<string,string> $headers extra headers (only the unsubscribe ones are sent, see MailMessage::ALLOWED_HEADERS)
     * @param string|null $template the kind of letter (App\Mail\MailTemplateCatalog); $vars its values
     * @return array{ok:bool,error:?string,source:?string,via:?string} error is a translation key ("error_mail_...") or the text of the problem
     */
    public function send(string $to, string $subject, string $text, ?string $html = null, ?string $only = null, bool $immediate = false, ?string $template = null, array $vars = [], array $headers = []): array
    {
        if (!MailMessage::isValidRecipient($to)) {
            return ['ok' => false, 'error' => 'Invalid recipient address.', 'source' => $only, 'via' => null];
        }

        return $this->transports->active()->send(new MailMessage($to, $subject, $text, $html, $only, $immediate, $template, array_map('strval', $vars), $headers))->toArray();
    }
}
