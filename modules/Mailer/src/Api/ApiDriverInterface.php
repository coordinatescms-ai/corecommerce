<?php

declare(strict_types=1);

namespace Modules\Mailer\Api;

use App\Mail\MailMessage;

/** One HTTP mail service (Brevo, SendGrid ...): how its request looks and how its answer is read. */
interface ApiDriverInterface
{
    public function code(): string;

    /** The address letters are posted to (never entered by a person). */
    public function endpoint(): string;

    /** @return list<string> "Name: value" lines, the key included */
    public function headers(string $apiKey): array;

    /** @return array<string,mixed> the JSON body */
    public function payload(MailMessage $message, string $fromAddress, string $fromName): array;

    /** The HTTP status that means "accepted". */
    public function successStatus(): int;

    /** A short reason from the answer of the service (empty when it has none). */
    public function reason(string $body): string;
}
