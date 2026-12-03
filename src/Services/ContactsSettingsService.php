<?php

namespace App\Services;

/** The "Contacts" block of the General settings: phone, email, address, working hours and social networks (shown in the footer). */
class ContactsSettingsService
{
    public const PREFIX = 'general.contact_';
    public const SOCIALS = ['facebook', 'instagram', 'x', 'youtube', 'telegram', 'tiktok', 'linkedin'];
    public const TEXT_FIELDS = ['phone', 'email', 'address', 'hours'];
    public const MAX = ['phone' => 30, 'email' => 150, 'address' => 500, 'hours' => 300, 'url' => 255];

    public function __construct(private SettingsService $settings)
    {
    }

    /** @return array<string,string> */
    public function formValues(): array
    {
        $stored = $this->settings->all();
        $values = [];

        foreach (self::TEXT_FIELDS as $field) {
            $values[$field] = (string) ($stored[self::PREFIX . $field] ?? '');
        }

        foreach (self::SOCIALS as $social) {
            $values['social_' . $social] = (string) ($stored[self::PREFIX . 'social_' . $social] ?? '');
        }

        return $values;
    }

    /** @return array{saved: bool, errors: array<string,string>, params: array<string,array>, values: array<string,string>} */
    public function save(array $input): array
    {
        $errors = [];
        $params = [];
        $values = [];
        $get = fn (string $name, bool $multiline): string => is_string($input[$name] ?? null)
            ? trim($multiline ? str_replace(["\0", "\r\n"], ['', "\n"], $input[$name]) : str_replace("\0", '', $input[$name]))
            : '';

        foreach (self::TEXT_FIELDS as $field) {
            $values[$field] = $get($field, in_array($field, ['address', 'hours'], true));

            if (mb_strlen($values[$field]) > self::MAX[$field]) {
                $errors[$field] = 'error_contacts_length';
                $params[$field] = ['max' => self::MAX[$field]];
            }
        }

        if ($values['phone'] !== '' && !preg_match('/^\+?[0-9 ()\-.]{3,30}$/', $values['phone'])) {
            $errors['phone'] = 'error_contacts_phone_invalid';
        }

        if ($values['email'] !== '' && !isset($errors['email']) && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'error_contacts_email_invalid';
        }

        foreach (self::SOCIALS as $social) {
            $field = 'social_' . $social;
            $values[$field] = $get($field, false);

            if ($values[$field] !== '' && !self::isHttpsUrl($values[$field])) {
                $errors[$field] = 'error_contacts_url_invalid';
            }
        }

        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        $rows = [];

        foreach ($values as $field => $value) {
            $rows[self::PREFIX . $field] = $value !== '' ? $value : null;
        }

        $this->settings->setMany($rows);

        return ['saved' => true, 'errors' => [], 'params' => [], 'values' => $values];
    }

    public static function isHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);

        return strlen($url) <= self::MAX['url'] && !preg_match('/[\s<>"\']/', $url) && $parts !== false
            && ($parts['scheme'] ?? '') === 'https'
            && isset($parts['host']) && preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?\.[A-Za-z]{2,}$/', $parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']);
    }
}
