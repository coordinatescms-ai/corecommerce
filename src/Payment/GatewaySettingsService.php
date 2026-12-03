<?php

namespace App\Payment;

use App\Services\SettingsService;

/** Admin side of the settings every gateway declares (keys, test mode). Secrets are never sent back to the browser. */
class GatewaySettingsService
{
    public function __construct(private GatewayRegistry $gateways, private SettingsService $settings, private PaymentSettings $reader)
    {
    }

    /** @return array<string,array{gateway:PaymentGatewayInterface,fields:array}> online gateways that have settings */
    public function forms(): array
    {
        $forms = [];

        foreach ($this->gateways->all() as $code => $gateway) {
            if ($gateway->settingsFields() === []) {
                continue;
            }

            $fields = [];

            foreach ($gateway->settingsFields() as $field) {
                $stored = (string) $this->settings->get(PaymentSettings::key($code, $field->key));
                $fields[] = [
                    'field' => $field,
                    'value' => $field->type === 'password' ? '' : ($stored !== '' ? $stored : $field->default),
                    'has_secret' => $field->type === 'password' && $stored !== '',
                ];
            }

            $forms[$code] = ['gateway' => $gateway, 'fields' => $fields];
        }

        return $forms;
    }

    /** @return array{saved: bool, errors: array<string,string>, values: array<string,string>} */
    public function save(string $code, array $input): array
    {
        if (!$this->gateways->has($code)) {
            return ['saved' => false, 'errors' => ['_' => 'error_payment_gateway_invalid'], 'values' => []];
        }

        $errors = [];
        $values = [];
        $write = [];
        $box = $this->reader->box();

        foreach ($this->gateways->get($code)->settingsFields() as $field) {
            $raw = $input[$field->key] ?? '';
            $value = is_string($raw) ? trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $raw) ?? '') : '';
            $storedKey = PaymentSettings::key($code, $field->key);
            $hasStored = (string) $this->settings->get($storedKey) !== '';

            if ($field->type === 'checkbox') {
                $value = $value === '1' ? '1' : '0';
            }

            if ($field->type === 'password' && $value === '' && $hasStored) {
                continue; // empty = keep the saved secret
            }

            if ($field->type !== 'password') {
                $values[$field->key] = $value;
            }

            if ($value === '' && $field->required && $field->type !== 'checkbox') {
                $errors[$field->key] = 'error_payment_field_required';
            } elseif (mb_strlen($value) > $field->maxLength) {
                $errors[$field->key] = 'error_payment_field_too_long';
            } elseif ($field->type === 'select' && !isset($field->options[$value])) {
                $errors[$field->key] = 'error_payment_option_invalid';
            } elseif ($field->type === 'password' && $value !== '') {
                $cipher = $box->encrypt($value);

                if ($cipher === null) {
                    $errors[$field->key] = 'error_payment_secret_unavailable';   // APP_KEY is too short: a secret is never stored in clear text
                } else {
                    $write[$storedKey] = $cipher;
                }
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
