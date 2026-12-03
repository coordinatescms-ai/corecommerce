<?php

namespace App\Payment\Contracts;

use App\Payment\PaymentGatewayInterface;
use CoreCommerce\Core\Plugin\PluginInterface;

/** A plugin (plugins/<name>/plugin.php, "type": "payment") that adds payment gateways. */
interface PaymentPluginInterface extends PluginInterface
{
    /** @return PaymentGatewayInterface[] */
    public function gateways(PaymentSettingsInterface $settings): array;

    /** Directory with <locale>/<file>.php translation files of the plugin, or null. */
    public function langPath(): ?string;
}
