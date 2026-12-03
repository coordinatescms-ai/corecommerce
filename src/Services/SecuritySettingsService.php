<?php

namespace App\Services;

use App\Security\TransportSecurity;

/**
 * "Security and SSL" block of the System page: redirect to HTTPS, HSTS and Content-Security-Policy.
 * Keys: security.*. Turning HTTPS features on is only accepted from a page opened over HTTPS,
 * so the administrator cannot lock themselves out.
 */
class SecuritySettingsService
{
    public const PREFIX = 'security.';
    public const CSP_MODES = ['off', 'report_only', 'enforce'];
    /** seconds => label key suffix */
    public const HSTS_AGES = [300 => 'test', 86400 => 'day', 604800 => 'week', 2592000 => 'month', 15552000 => 'half_year', 31536000 => 'year', 63072000 => 'two_years'];
    public const PRELOAD_MIN_AGE = 31536000;

    public function __construct(private SettingsService $settings)
    {
    }

    /** @return array{https_redirect: bool, hsts: bool, hsts_max_age: int, hsts_subdomains: bool, hsts_preload: bool, csp_mode: string} */
    public function formValues(): array
    {
        $s = $this->settings->all();
        $flag = fn (string $key): bool => ($s[self::PREFIX . $key] ?? '0') === '1';
        $age = (int) ($s[self::PREFIX . 'hsts_max_age'] ?? 300);
        $mode = (string) ($s[self::PREFIX . 'csp_mode'] ?? 'off');

        return [
            'https_redirect' => $flag('https_redirect'),
            'hsts' => $flag('hsts'),
            'hsts_max_age' => isset(self::HSTS_AGES[$age]) ? $age : 300,
            'hsts_subdomains' => $flag('hsts_subdomains'),
            'hsts_preload' => $flag('hsts_preload'),
            'csp_mode' => in_array($mode, self::CSP_MODES, true) ? $mode : 'off',
        ];
    }

    /**
     * @param array $input raw $_POST
     * @return array{saved: bool, errors: array<string,string>, values: array}
     */
    public function save(array $input, TransportSecurity $transport): array
    {
        $errors = [];
        $values = [
            'https_redirect' => ($input['https_redirect'] ?? '') === '1',
            'hsts' => ($input['hsts'] ?? '') === '1',
            'hsts_max_age' => is_string($input['hsts_max_age'] ?? null) && ctype_digit($input['hsts_max_age']) ? (int) $input['hsts_max_age'] : 0,
            'hsts_subdomains' => ($input['hsts_subdomains'] ?? '') === '1',
            'hsts_preload' => ($input['hsts_preload'] ?? '') === '1',
            'csp_mode' => is_string($input['csp_mode'] ?? null) ? $input['csp_mode'] : '',
        ];

        if (!isset(self::HSTS_AGES[$values['hsts_max_age']])) {
            $errors['hsts_max_age'] = 'error_security_hsts_age';
        }

        if (!in_array($values['csp_mode'], self::CSP_MODES, true)) {
            $errors['csp_mode'] = 'error_security_csp_mode';
        }

        if ($values['https_redirect'] && !$transport->isSecure()) {
            $errors['https_redirect'] = 'error_security_need_https';
        }

        if ($values['hsts']) {
            if (!$transport->isSecure()) {
                $errors['hsts'] = 'error_security_need_https';
            } elseif (!$values['https_redirect']) {
                $errors['hsts'] = 'error_security_hsts_needs_redirect';
            }
        }

        if ($values['hsts_preload'] && !isset($errors['hsts_max_age']) && ($values['hsts_max_age'] < self::PRELOAD_MIN_AGE || !$values['hsts_subdomains'])) {
            $errors['hsts_preload'] = 'error_security_preload';
        }

        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'values' => $values];
        }

        $rows = [];

        foreach ($values as $key => $value) {
            $rows[self::PREFIX . $key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        }

        $this->settings->setMany($rows);

        return ['saved' => true, 'errors' => [], 'values' => $values];
    }
}
