<?php

declare(strict_types=1);

namespace Modules\Mailer\Api;

use App\Mail\MailMessage;

/** Brevo (ex Sendinblue) transactional e-mail: POST /v3/smtp/email, answer 201. */
final class BrevoDriver implements ApiDriverInterface
{
    public function code(): string
    {
        return 'brevo';
    }

    public function endpoint(): string
    {
        return 'https://api.brevo.com/v3/smtp/email';
    }

    public function headers(string $apiKey): array
    {
        return ['api-key: ' . $apiKey];
    }

    public function payload(MailMessage $message, string $fromAddress, string $fromName): array
    {
        $sender = ['email' => $fromAddress];

        if ($fromName !== '') {
            $sender['name'] = $fromName;
        }

        $body = ['sender' => $sender, 'to' => [['email' => $message->to]], 'subject' => $message->subject, 'textContent' => $message->text];

        if ($message->html !== null) {
            $body['htmlContent'] = $message->html;
        }

        if ($message->safeHeaders() !== []) {
            $body['headers'] = $message->safeHeaders();
        }

        return $body;
    }

    public function successStatus(): int
    {
        return 201;
    }

    public function reason(string $body): string
    {
        $data = json_decode($body, true);

        return is_array($data) ? trim((string) ($data['message'] ?? '')) : '';
    }
}
