<?php

namespace App\Services;

use App\Delivery\CarrierRegistry;
use App\Delivery\CarrierSettings;

/** Admin side of the settings every carrier declares (API key, sender data). Secrets are never sent back to the browser. */
class CarrierSettingsService
{
    public function __construct(private CarrierRegistry $carriers, private SettingsService $settings, private ?DeliveryMethodService $methods = null)
    {
    }

    /**
     * @return array<string,array{carrier:\App\Delivery\Contracts\CarrierInterface,fields:array}> carriers that have settings
     */
    public function forms(): array
    {
        $forms = [];

        foreach ($this->carriers->all() as $code => $carrier) {
            // Plugin carriers always get a card (their method: name, price, "enabled"); built-in ones only if they have settings.
            if ($carrier->settingsFields() === [] && $this->carriers->isBuiltin($code)) {
                continue;
            }

            $fields = [];

            foreach ($carrier->settingsFields() as $field) {
                $stored = $this->settings->get(CarrierSettings::PREFIX . $code . '.' . $field->key);
                $fields[] = [
                    'field' => $field,
                    'value' => $field->type === 'password' ? '' : (string) $stored,
                    'has_secret' => $field->type === 'password' && $stored !== null && $stored !== '',
                ];
            }

            $forms[$code] = ['carrier' => $carrier, 'fields' => $fields, 'method' => $this->methods?->forCarrier($code), 'builtin' => $this->carriers->isBuiltin($code)];
        }

        return $forms;
    }

    /**
     * @return array{saved: bool, errors: array<string,string>, values: array<string,string>}
     */
    public function save(string $code, array $input): array
    {
        if (!$this->carriers->has($code)) {
            return ['saved' => false, 'errors' => ['_' => 'error_delivery_carrier_invalid'], 'values' => []];
        }

        $errors = [];
        $values = [];
        $write = [];

        foreach ($this->carriers->get($code)->settingsFields() as $field) {
            $raw = $input[$field->key] ?? '';
            $value = is_string($raw) ? trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $raw) ?? '') : '';
            $storedKey = CarrierSettings::PREFIX . $code . '.' . $field->key;
            $hasStored = (string) $this->settings->get($storedKey) !== '';

            if ($field->type === 'password' && $value === '' && $hasStored) {
                continue; // empty = keep the saved secret
            }

            if ($field->type !== 'password') {
                $values[$field->key] = $value;
            }

            if ($value === '' && $field->required) {
                $errors[$field->key] = 'error_delivery_field_required';
            } elseif (mb_strlen($value) > $field->maxLength) {
                $errors[$field->key] = 'error_delivery_field_too_long';
            } else {
                $write[$storedKey] = $value !== '' ? $value : null;
            }
        }

        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'values' => $values];
        }

        $this->settings->setMany($write);

        return ['saved' => true, 'errors' => [], 'values' => $values];
    }
}
