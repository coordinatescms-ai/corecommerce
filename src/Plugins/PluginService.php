<?php

namespace App\Plugins;

use App\Delivery\CarrierRegistry;
use App\Delivery\Contracts\CarrierPluginInterface;
use App\Delivery\CarrierSettings;
use App\Payment\Contracts\PaymentPluginInterface;
use App\Payment\Contracts\PaymentSettingsInterface;
use App\Payment\GatewayRegistry;

/** Enable / disable / delete (the central place of plugin management). Every method returns a translation key on failure. */
class PluginService
{
    /** Types that have a loader in the core now. */
    public const SUPPORTED_TYPES = ['delivery', 'payment', 'other'];

    public function __construct(
        private PluginCatalog $catalog,
        private PluginRepository $repository,
        private PluginRuntime $runtime,
        private PluginInstaller $installer,
        private CarrierRegistry $carriers,
        private CarrierSettings $carrierSettings,
        private ?GatewayRegistry $gateways = null,
        private ?PaymentSettingsInterface $paymentSettings = null,
        private ?\App\Licensing\LicenseService $licenses = null
    ) {
    }

    /** @return array{ok: bool, error: ?string} */
    public function enable(string $slug): array
    {
        $entry = $this->catalog->find($slug);

        if ($entry === null) {
            return $this->fail('error_plugin_not_found');
        }

        if ($entry['manifest'] === null) {
            return $this->fail($entry['error']);
        }

        if ($entry['enabled']) {
            return ['ok' => true, 'error' => null];
        }

        if (!$entry['compatible']) {
            return $this->fail('error_plugin_incompatible_short');
        }

        if (!in_array($entry['manifest']['type'], self::SUPPORTED_TYPES, true)) {
            return $this->fail('error_plugin_type_unsupported');
        }

        if ($entry['manifest']['paid'] && ($this->licenses === null || !$this->licenses->allowsRun($slug, $entry['manifest']['license_grace_days']))) {
            return $this->fail('error_plugin_license_required');
        }

        try {
            $plugin = $this->runtime->instantiate($entry);
        } catch (\Throwable $e) {
            error_log("Plugin \"{$slug}\" cannot be enabled: " . $e->getMessage());

            return $this->fail('error_plugin_load_failed');
        }

        if ($entry['manifest']['type'] === 'delivery') {
            if (!$plugin instanceof CarrierPluginInterface) {
                return $this->fail('error_plugin_contract');
            }

            try {
                foreach ($plugin->carriers($this->carrierSettings) as $carrier) {
                    if ($this->carriers->has($carrier->code())) {
                        return $this->fail('error_plugin_carrier_conflict');
                    }
                }
            } catch (\Throwable $e) {
                error_log("Plugin \"{$slug}\" carriers: " . $e->getMessage());

                return $this->fail('error_plugin_load_failed');
            }
        }

        if ($entry['manifest']['type'] === 'payment') {
            if (!$plugin instanceof PaymentPluginInterface || $this->gateways === null || $this->paymentSettings === null) {
                return $this->fail('error_plugin_contract');
            }

            try {
                foreach ($plugin->gateways($this->paymentSettings) as $gateway) {
                    if ($this->gateways->has($gateway->code())) {
                        return $this->fail('error_plugin_gateway_conflict');
                    }
                }
            } catch (\Throwable $e) {
                error_log("Plugin \"{$slug}\" gateways: " . $e->getMessage());

                return $this->fail('error_plugin_load_failed');
            }
        }

        if ($plugin instanceof \App\Plugins\Capabilities\ProvidesMigrations) {
            try {
                $migrated = PluginMigrations::run($slug, $plugin);

                if ($migrated['failed'] !== null) {
                    error_log("Plugin \"{$slug}\" migration {$migrated['failed']} failed: " . (string) $migrated['error']);

                    return $this->fail('error_plugin_migration_failed');
                }
            } catch (\Throwable $e) {
                error_log("Plugin \"{$slug}\" migrations: " . $e->getMessage());

                return $this->fail('error_plugin_migration_failed');
            }
        }

        try {
            $plugin->activate();
        } catch (\Throwable $e) {
            error_log("Plugin \"{$slug}\" activate(): " . $e->getMessage());

            return $this->fail('error_plugin_load_failed');
        }

        $this->repository->setEnabled($slug, true);

        return ['ok' => true, 'error' => null];
    }

    /** @return array{ok: bool, error: ?string} */
    public function disable(string $slug): array
    {
        $entry = $this->catalog->find($slug);

        if ($entry === null) {
            return $this->fail('error_plugin_not_found');
        }

        if ($entry['manifest'] !== null && $entry['enabled']) {
            try {
                $this->runtime->instantiate($entry)->deactivate();
            } catch (\Throwable $e) {
                error_log("Plugin \"{$slug}\" deactivate(): " . $e->getMessage()); // a broken plugin must still be switchable off
            }
        }

        $this->repository->setEnabled($slug, false);

        return ['ok' => true, 'error' => null];
    }

    /** Only a switched-off plugin can be deleted. Its settings stay (so a reinstall finds them). */
    public function delete(string $slug): array
    {
        $entry = $this->catalog->find($slug);

        if ($entry === null) {
            return $this->fail('error_plugin_not_found');
        }

        if ($entry['enabled']) {
            return $this->fail('error_plugin_delete_enabled');
        }

        $this->installer->removeTree($entry['path']);
        $this->repository->forget($slug);

        return ['ok' => !is_dir($entry['path']), 'error' => is_dir($entry['path']) ? 'error_plugin_write_failed' : null];
    }

    private function fail(?string $key): array
    {
        return ['ok' => false, 'error' => $key];
    }
}
