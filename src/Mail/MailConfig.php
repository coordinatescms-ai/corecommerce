<?php

namespace App\Mail;

/** Where and how mail is sent. source: 'database' (Settings → General) or 'env' (.env). mailer: 'smtp' or 'log' (writes to storage/logs/mail.log). */
final class MailConfig
{
    public const ENCRYPTIONS = ['none', 'tls', 'ssl'];
    public const DEFAULT_PORTS = ['none' => 25, 'tls' => 587, 'ssl' => 465];

    public function __construct(
        public readonly string $mailer,
        public readonly string $host,
        public readonly int $port,
        public readonly string $username,
        #[\SensitiveParameter] public readonly string $password,
        public readonly string $encryption,
        public readonly string $fromAddress,
        public readonly string $fromName,
        public readonly string $source,
    ) {
    }

    public function describe(): string
    {
        return $this->mailer === 'log' ? 'log' : $this->host . ':' . $this->port;
    }
}
