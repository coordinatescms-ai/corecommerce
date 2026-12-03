<?php

namespace App\Payment\Contracts;

/** Read access of a gateway to the settings the administrator saved for it (secrets are already decrypted). */
interface PaymentSettingsInterface
{
    public function get(string $gatewayCode, string $key, ?string $default = null): ?string;
}
