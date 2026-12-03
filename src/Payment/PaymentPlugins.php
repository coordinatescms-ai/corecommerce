<?php

namespace App\Payment;

use App\Payment\Contracts\PaymentPluginInterface;
use App\Payment\Contracts\PaymentSettingsInterface;
use App\Plugins\PluginRuntime;
use CoreCommerce\Core\I18n\Translator;

/**
 * Connects payment plugins to the core: the runtime loads the enabled plugins and this class takes the gateways of those that are payment plugins.
 * A plugin whose gateways clash with others is skipped as a whole and logged: it never takes the shop down.
 */
class PaymentPlugins
{
    private bool $loaded = false;

    public function __construct(
        private PluginRuntime $runtime,
        private GatewayRegistry $registry,
        private PaymentSettingsInterface $settings,
        private ?Translator $translator = null
    ) {
    }

    public function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $this->loaded = true;

        foreach ($this->runtime->load() as $slug => $plugin) {
            if (!$plugin instanceof PaymentPluginInterface) {
                continue;
            }

            try {
                $staged = new GatewayRegistry();
                $codes = [];

                foreach ($plugin->gateways($this->settings) as $gateway) {
                    if ($this->registry->has($gateway->code())) {
                        throw new \LogicException("Gateway \"{$gateway->code()}\" is already registered.");
                    }

                    $codes[$gateway->code()] = $gateway;
                    $staged->register($gateway);   // also checks the code
                }

                foreach ($codes as $gateway) {
                    $this->registry->register($gateway);
                }

                $lang = $plugin->langPath();

                if ($lang !== null && $this->translator !== null && is_dir($lang)) {
                    $this->translator->addPath($lang);
                }
            } catch (\Throwable $e) {
                error_log("Payment plugin \"{$slug}\" was not loaded: " . $e->getMessage());
            }
        }
    }
}
