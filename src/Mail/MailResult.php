<?php

namespace App\Mail;

/** The answer of a transport. error is a translation key ("error_mail_...") or the text of the problem. */
final class MailResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $error = null,
        public readonly ?string $source = null,
        public readonly ?string $via = null,
    ) {
    }

    /** @return array{ok:bool,error:?string,source:?string,via:?string} */
    public function toArray(): array
    {
        return ['ok' => $this->ok, 'error' => $this->error, 'source' => $this->source, 'via' => $this->via];
    }
}
