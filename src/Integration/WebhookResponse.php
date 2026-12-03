<?php

declare(strict_types=1);

namespace App\Integration;

/** The answer to the outside system. */
final class WebhookResponse
{
    public function __construct(
        public readonly int $status = 200,
        public readonly string $body = 'OK',
        public readonly string $contentType = 'text/plain; charset=utf-8'
    ) {
    }

    public static function ok(string $body = 'OK'): self
    {
        return new self(200, $body);
    }

    /** @param array<mixed> $data */
    public static function json(array $data, int $status = 200): self
    {
        return new self($status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}', 'application/json; charset=utf-8');
    }
}
