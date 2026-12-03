<?php

namespace App\Delivery;

use App\Delivery\Contracts\CarrierPluginInterface;
use App\Plugins\PluginRuntime;
use CoreCommerce\Core\I18n\Translator;

/**
 * Connects delivery plugins to the core. Which plugins are on is decided on the Plugins page; the runtime loads
 * the enabled ones and this class takes the carriers of those that are delivery plugins. The built-in carriers are always there.
 * A plugin whose carriers clash with others is skipped as a whole and logged: it never takes the shop down.
 */
class DeliveryPlugins
{
    private bool $loaded = false;

    public function __construct(
        private PluginRuntime $runtime,
        private CarrierRegistry $registry,
        private CarrierSettings $carrierSettings,
        private ?Translator $translator = null
    ) {
    }

    public function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $this->loaded = true;
        $this->registry->register(new Carriers\PickupCarrier(), true);
        $this->registry->register(new Carriers\CourierCarrier(), true);

        foreach ($this->runtime->load() as $slug => $plugin) {
            if (!$plugin instanceof CarrierPluginInterface) {
                continue;
            }

            try {
                $staged = new CarrierRegistry();

                foreach ($plugin->carriers($this->carrierSettings) as $carrier) {
                    $staged->register($carrier);
                }

                foreach ($staged->all() as $carrier) {
                    $this->registry->register($carrier);
                }

                $lang = $plugin->langPath();

                if ($lang !== null && $this->translator !== null && is_dir($lang)) {
                    $this->translator->addPath($lang);
                }
            } catch (\Throwable $e) {
                error_log("Delivery plugin \"{$slug}\" was not loaded: " . $e->getMessage());
            }
        }
    }
}
