<?php

declare(strict_types=1);

namespace Modules\Mailer;

use App\Mail\MailMessage;
use App\Support\Queue\FailureAwareInterface;
use App\Support\Queue\JobHandlerInterface;

/** Queue job "mailer.send": sends one stored letter. Repeating it is safe: a letter that is already sent is skipped. */
final class SendMailJob implements JobHandlerInterface, FailureAwareInterface
{
    public function __construct(private MailQueue $queue, private MailerTransport $transport)
    {
    }

    public function handle(array $payload): void
    {
        $row = $this->queue->find((int) ($payload['id'] ?? 0));

        if ($row === null || $row['status'] === 'sent' || $row['body_text'] === null) {
            return;
        }

        $id = (int) $row['id'];
        $this->queue->markAttempt($id);
        $result = $this->transport->send(new MailMessage($row['to_email'], $row['subject'], $row['body_text'], $row['body_html'], $row['only_source'], true));

        if (!$result->ok) {
            $error = (string) $result->error;
            $this->queue->markError($id, $error, false);

            throw new \RuntimeException($error);
        }

        $this->queue->markSent($id);
    }

    public function failed(array $payload, \Throwable $error): void
    {
        $id = (int) ($payload['id'] ?? 0);

        if ($id > 0) {
            $this->queue->markError($id, $error->getMessage(), true);
        }
    }
}
