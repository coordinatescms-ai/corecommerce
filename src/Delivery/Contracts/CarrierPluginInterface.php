<?php

namespace App\Delivery\Contracts;

use CoreCommerce\Core\Plugin\PluginInterface;

/**
 * A plugin (folder plugins/<name>/plugin.php) that adds delivery services.
 * The plugin hands its carriers to the core; it never touches the core's internals.
 */
interface CarrierPluginInterface extends PluginInterface
{
    /**
     * @return CarrierInterface[]
     */
    public function carriers(CarrierSettingsInterface $settings): array;

    /** Directory with <locale>/<file>.php translation files of the plugin, or null. */
    public function langPath(): ?string;
}
