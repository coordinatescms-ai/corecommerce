<?php

namespace App\Mail;

use App\Mail\Contracts\MailTransportInterface;
use App\Services\SettingsService;

/**
 * The transports the shop can send with. 'builtin' (PHPMailer, settings of the System page / .env) is always there.
 * A module adds its own with register(); the one that is used is chosen by the setting "mail.driver".
 * A chosen code that is not registered (the module was removed) falls back to the built-in transport: mail never stops.
 */
final class MailTransportRegistry
{
    public const BUILTIN = 'builtin';
    public const SETTING = 'mail.driver';

    /** @var array<string,MailTransportInterface|\Closure> */
    private array $transports = [];

    public function __construct(private SettingsService $settings, MailTransportInterface $builtin)
    {
        $this->transports[self::BUILTIN] = $builtin;
    }

    /** @param MailTransportInterface|\Closure $transport an object, or a function that creates it on first use */
    public function register(string $code, MailTransportInterface|\Closure $transport): void
    {
        if ($code === self::BUILTIN || !preg_match('/^[a-z][a-z0-9_]{0,31}$/', $code)) {
            throw new \InvalidArgumentException('Invalid mail transport code.');
        }

        $this->transports[$code] = $transport;
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_keys($this->transports);
    }

    public function has(string $code): bool
    {
        return isset($this->transports[$code]);
    }

    /** The code that is really used now (the setting, or the built-in when it is not set or not registered). */
    public function activeCode(): string
    {
        $code = (string) $this->settings->get(self::SETTING, self::BUILTIN);

        return $this->has($code) ? $code : self::BUILTIN;
    }

    public function active(): MailTransportInterface
    {
        return $this->get($this->activeCode());
    }

    public function get(string $code): MailTransportInterface
    {
        $transport = $this->transports[$code] ?? $this->transports[self::BUILTIN];

        if ($transport instanceof \Closure) {
            $transport = $transport();
            $this->transports[$code] = $transport;
        }

        return $transport;
    }
}
