<?php

declare(strict_types=1);

namespace App\Integration;

/** An incoming call from an outside system (WMS, ERP, accounting): the raw body is kept as it came, because a signature is computed over it. */
final class WebhookRequest
{
    /**
     * @param array<string, string> $headers names in lower case ("x-signature")
     * @param array<string, mixed> $query
     */
    public function __construct(
        public readonly string $channel,
        public readonly string $body,
        public readonly array $headers = [],
        public readonly array $query = [],
        public readonly string $ip = ''
    ) {
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /**
     * The body as JSON (an object or a list).
     *
     * @return array<mixed>
     * @throws InvalidWebhookException
     */
    public function json(): array
    {
        try {
            $data = json_decode($this->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidWebhookException('Body is not valid JSON.');
        }

        if (!is_array($data)) {
            throw new InvalidWebhookException('Body must be a JSON object or list.');
        }

        return $data;
    }
}
