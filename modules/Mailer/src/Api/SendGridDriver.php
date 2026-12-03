<?php

declare(strict_types=1);

namespace Modules\Mailer\Api;

use App\Mail\MailMessage;

/** SendGrid v3 Mail Send: POST /v3/mail/send, answer 202 (the text/plain part must come first). */
final class SendGridDriver implements ApiDriverInterface
{
    public function code(): string
    {
        return 'sendgrid';
    }

    public function endpoint(): string
    {
        return 'https://api.sendgrid.com/v3/mail/send';
    }

    public function headers(string $apiKey): array
    {
        return ['Authorization: Bearer ' . $apiKey];
    }

    public function payload(MailMessage $message, string $fromAddress, string $fromName): array
    {
        $from = ['email' => $fromAddress];

        if ($fromName !== '') {
            $from['name'] = $fromName;
        }

        $content = [['type' => 'text/plain', 'value' => $message->text !== '' ? $message->text : ' ']];

        if ($message->html !== null && $message->html !== '') {
            $content[] = ['type' => 'text/html', 'value' => $message->html];
        }

        $body = ['personalizations' => [['to' => [['email' => $message->to]]]], 'from' => $from, 'subject' => $message->subject, 'content' => $content];

        if ($message->safeHeaders() !== []) {
            $body['headers'] = $message->safeHeaders();
        }

        return $body;
    }

    public function successStatus(): int
    {
        return 202;
    }

    public function reason(string $body): string
    {
        $data = json_decode($body, true);
        $first = is_array($data) && is_array($data['errors'] ?? null) ? ($data['errors'][0] ?? null) : null;

        return is_array($first) ? trim((string) ($first['message'] ?? '')) : '';
    }
}
