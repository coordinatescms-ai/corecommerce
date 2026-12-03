<?php

declare(strict_types=1);

namespace App\Integration;

/** The receivers of outside calls, by channel. A plugin adds its own in boot(). */
class WebhookReceiverRegistry
{
    public const CHANNEL_PATTERN = '/^[a-z0-9][a-z0-9_-]{1,39}$/';

    /** @var array<string, WebhookReceiverInterface> */
    private array $receivers = [];

    public function register(WebhookReceiverInterface $receiver): void
    {
        $channel = $receiver->channel();

        if (preg_match(self::CHANNEL_PATTERN, $channel) !== 1) {
            throw new \InvalidArgumentException('Invalid webhook channel.');
        }

        if (isset($this->receivers[$channel])) {
            throw new \LogicException('Webhook channel "' . $channel . '" is already registered.');
        }

        $this->receivers[$channel] = $receiver;
    }

    public function get(string $channel): ?WebhookReceiverInterface
    {
        return $this->receivers[$channel] ?? null;
    }

    /** @return list<string> */
    public function channels(): array
    {
        return array_keys($this->receivers);
    }
}
