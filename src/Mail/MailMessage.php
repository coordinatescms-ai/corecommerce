<?php

namespace App\Mail;

use PHPMailer\PHPMailer\PHPMailer;

/** One letter to one recipient. $only: null = normal settings rule, 'database' or 'env' = exactly that place (used by the test letter). */
final class MailMessage
{
    public function __construct(
        public readonly string $to,
        public readonly string $subject,
        public readonly string $text,
        public readonly ?string $html = null,
        public readonly ?string $only = null,
        /** true = send now, never through a queue (the test letter must show the real result) */
        public readonly bool $immediate = false,
        /** the kind of letter (a code of MailTemplateCatalog) and its values: lets a module restyle or replace the text; the text given above is always complete */
        public readonly ?string $template = null,
        /** @var array<string,string> */
        public readonly array $vars = [],
        /** @var array<string,string> extra letter headers; only those of ALLOWED_HEADERS are ever sent (see safeHeaders) */
        public readonly array $headers = [],
    ) {
    }

    /** The only extra headers a caller may set: the unsubscribe headers of marketing letters (RFC 2369 / RFC 8058). */
    public const ALLOWED_HEADERS = ['List-Unsubscribe', 'List-Unsubscribe-Post'];

    /** @return array<string,string> the allowed headers, values on one line (a line break would let a value add more headers) */
    public function safeHeaders(): array
    {
        $clean = [];

        foreach ($this->headers as $name => $value) {
            if (in_array($name, self::ALLOWED_HEADERS, true) && is_string($value)) {
                $line = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', $value) ?? '');

                if ($line !== '') {
                    $clean[$name] = $line;
                }
            }
        }

        return $clean;
    }

    /** Only a plain address: no names, lists or anything that could add recipients. */
    public static function isValidRecipient(string $to): bool
    {
        return strlen($to) <= 254 && !preg_match('/[\s<>,;"\\\\]/', $to) && PHPMailer::validateAddress($to);
    }
}
