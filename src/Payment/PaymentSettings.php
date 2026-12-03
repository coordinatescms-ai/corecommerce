<?php

namespace App\Payment;

use App\Payment\Contracts\PaymentSettingsInterface;
use App\Security\SecretBox;
use App\Services\SettingsService;
use CoreCommerce\Core\Application;

/** Gateway settings live in the shared settings table: payment.gateway.<code>.<key>. Secrets are stored encrypted (SecretBox) and given decrypted. */
class PaymentSettings implements PaymentSettingsInterface
{
    public const PREFIX = 'payment.gateway.';

    public function __construct(private SettingsService $settings)
    {
    }

    public function get(string $gatewayCode, string $key, ?string $default = null): ?string
    {
        $value = $this->settings->get(self::key($gatewayCode, $key));

        if ($value === null || $value === '') {
            return $default;
        }

        if (str_starts_with($value, 'enc:v1:')) {
            return $this->box()->decrypt($value) ?? $default;
        }

        return $value;
    }

    public static function key(string $gatewayCode, string $key): string
    {
        return self::PREFIX . $gatewayCode . '.' . $key;
    }

    public function box(): SecretBox
    {
        return new SecretBox((string) (Application::getInstance()->getConfig('app.key') ?? ''));
    }
}
