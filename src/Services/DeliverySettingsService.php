<?php

namespace App\Services;

use App\Delivery\IsoCountries;

/** Settings of the "Delivery" tab that are not tied to one method: shipping in the total, countries. */
class DeliverySettingsService
{
    public const PREFIX = 'delivery.';
    public const MAX_COUNTRIES = 250;

    public function __construct(private SettingsService $settings)
    {
    }

    /** Whether the delivery price is added to the order total (default: yes). */
    public function includeCost(): bool
    {
        return $this->settings->get(self::PREFIX . 'include_cost', '1') === '1';
    }

    /** Whether the order status follows the delivery status (shipped / delivered / returned). Off by default: the shop decides by itself. */
    public function autoOrderStatus(): bool
    {
        return $this->settings->get(self::PREFIX . 'auto_order_status', '0') === '1';
    }

    /**
     * "Activate for sale / delivery": checkout lets the buyer choose the country and the region. Off (default): the shop sets the country itself
     * (see CheckoutCountryService) and checkout does not ask.
     */
    public function countryChoice(): bool
    {
        return $this->settings->get(self::PREFIX . 'country_choice', '0') === '1';
    }

    /** @return string[] allowed ISO codes; [] = no restriction */
    public function countries(): array
    {
        return $this->parseCountries((string) $this->settings->get(self::PREFIX . 'countries', ''));
    }

    public function defaultCountry(): ?string
    {
        $code = $this->settings->get(self::PREFIX . 'default_country');

        return $code !== null && IsoCountries::isValid($code) ? $code : null;
    }

    public function isCountryAllowed(string $code): bool
    {
        $allowed = $this->countries();

        return IsoCountries::isValid($code) && ($allowed === [] || in_array($code, $allowed, true));
    }

    /** @return array{include_cost: bool, country_choice: bool, auto_order_status: bool, countries: string, default_country: string} */
    public function formValues(): array
    {
        return [
            'include_cost' => $this->includeCost(),
            'country_choice' => $this->countryChoice(),
            'auto_order_status' => $this->autoOrderStatus(),
            'countries' => implode(', ', $this->countries()),
            'default_country' => (string) $this->defaultCountry(),
        ];
    }

    /**
     * @return array{saved: bool, errors: array<string,string>, params: array<string,array>, values: array}
     */
    public function save(array $input): array
    {
        $errors = [];
        $params = [];
        $rawCountries = is_string($input['countries'] ?? null) ? $input['countries'] : '';
        $default = strtoupper(trim(is_string($input['default_country'] ?? null) ? $input['default_country'] : ''));
        $codes = [];

        foreach (preg_split('/[\s,;]+/', strtoupper($rawCountries), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $code) {
            if (!IsoCountries::isValid($code)) {
                $errors['countries'] = 'error_delivery_country_invalid';
                $params['countries'] = ['code' => mb_substr($code, 0, 10)];
                break;
            }

            $codes[$code] = $code;
        }

        $codes = array_values($codes);

        if (!isset($errors['countries']) && count($codes) > self::MAX_COUNTRIES) {
            $errors['countries'] = 'error_delivery_countries_too_many';
        }

        if ($default !== '') {
            if (!IsoCountries::isValid($default)) {
                $errors['default_country'] = 'error_delivery_country_invalid';
                $params['default_country'] = ['code' => mb_substr($default, 0, 10)];
            } elseif ($codes !== [] && !in_array($default, $codes, true)) {
                $errors['default_country'] = 'error_delivery_default_not_allowed';
            }
        }

        $values = ['include_cost' => !empty($input['include_cost']), 'country_choice' => !empty($input['country_choice']), 'auto_order_status' => !empty($input['auto_order_status']), 'countries' => implode(', ', $codes), 'default_country' => $default];

        if ($errors !== []) {
            // keep what the user typed so that he can fix it
            $values['countries'] = trim($rawCountries);

            return ['saved' => false, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        $this->settings->setMany([
            self::PREFIX . 'include_cost' => $values['include_cost'] ? '1' : '0',
            self::PREFIX . 'country_choice' => $values['country_choice'] ? '1' : '0',
            self::PREFIX . 'auto_order_status' => $values['auto_order_status'] ? '1' : '0',
            self::PREFIX . 'countries' => implode(',', $codes),
            self::PREFIX . 'default_country' => $default !== '' ? $default : null,
        ]);

        return ['saved' => true, 'errors' => [], 'params' => [], 'values' => $values];
    }

    /** @return string[] */
    private function parseCountries(string $csv): array
    {
        $codes = [];

        foreach (explode(',', $csv) as $code) {
            $code = strtoupper(trim($code));

            if (IsoCountries::isValid($code)) {
                $codes[$code] = $code;
            }
        }

        return array_values($codes);
    }
}
