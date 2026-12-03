<?php

namespace App\Social;

use App\Security\SecretBox;
use App\Services\SettingsService;
use App\Support\StoreInfo;
use CoreCommerce\Core\Application;

/**
 * Settings → General → "Social login": per provider an on/off switch, Client ID and Client Secret.
 * Keys: social.<provider>.enabled | client_id | client_secret (the secret is encrypted with APP_KEY and never sent back to the page).
 */
final class SocialSettingsService
{
    public const PREFIX = 'social.';
    public const ID_MAX = 255;
    public const SECRET_MAX = 255;

    public function __construct(private SettingsService $settings, private StoreInfo $store)
    {
    }

    /** @return array<string,array{enabled:bool,client_id:string,has_secret:bool,redirect_uri:string}> */
    public function formValues(): array
    {
        $out = [];

        foreach (array_keys(SocialProviders::all()) as $code) {
            $out[$code] = [
                'enabled' => $this->get($code, 'enabled') === '1',
                'client_id' => $this->get($code, 'client_id'),
                'has_secret' => $this->get($code, 'client_secret') !== '',
                'redirect_uri' => $this->redirectUri($code),
            ];
        }

        return $out;
    }

    /** The address to register at the provider ("Authorized redirect URI"): it must match the one used at login. */
    public function redirectUri(string $code): string
    {
        return $this->store->absoluteUrl('/auth/' . $code . '/callback');
    }

    /**
     * @param array<string,mixed> $input form: [provider => [enabled, client_id, client_secret, clear_secret]]
     * @return array{saved:bool, errors:array<string,string>, values:array<string,array<string,mixed>>}
     */
    public function save(array $input): array
    {
        $errors = [];
        $rows = [];
        $values = $this->formValues();
        $box = $this->box();

        foreach (array_keys(SocialProviders::all()) as $code) {
            $in = is_array($input[$code] ?? null) ? $input[$code] : [];
            $enabled = ($in['enabled'] ?? '') === '1';
            $id = is_string($in['client_id'] ?? null) ? trim(preg_replace('/[\x00-\x1F\x7F\s]+/u', '', $in['client_id']) ?? '') : '';
            $secret = is_string($in['client_secret'] ?? null) ? trim($in['client_secret']) : '';
            $clear = ($in['clear_secret'] ?? '') === '1';
            $hadSecret = $values[$code]['has_secret'];
            $values[$code]['enabled'] = $enabled;
            $values[$code]['client_id'] = mb_substr($id, 0, self::ID_MAX);

            if (mb_strlen($id) > self::ID_MAX || mb_strlen($secret) > self::SECRET_MAX || str_contains($secret, "\0")) {
                $errors[$code] = 'error_social_too_long';
                continue;
            }

            $stored = null;

            if ($secret !== '') {
                $stored = $box->encrypt($secret);

                if ($stored === null) {
                    $errors[$code] = 'error_social_need_app_key';
                    continue;
                }
            }

            $willHaveSecret = $stored !== null || ($hadSecret && !$clear);

            if ($enabled && ($id === '' || !$willHaveSecret)) {
                $errors[$code] = 'error_social_incomplete';
                continue;
            }

            $rows[self::PREFIX . $code . '.enabled'] = $enabled ? '1' : '0';
            $rows[self::PREFIX . $code . '.client_id'] = $id !== '' ? $id : null;

            if ($stored !== null) {
                $rows[self::PREFIX . $code . '.client_secret'] = $stored;
                $values[$code]['has_secret'] = true;
            } elseif ($clear) {
                $rows[self::PREFIX . $code . '.client_secret'] = null;
                $values[$code]['has_secret'] = false;
            }
        }

        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'values' => $values];
        }

        $this->settings->setMany($rows);

        return ['saved' => true, 'errors' => [], 'values' => $values];
    }

    /** True when the stored secret cannot be decrypted any more (APP_KEY changed). */
    public function secretUnreadable(string $code): bool
    {
        $stored = $this->get($code, 'client_secret');

        return $stored !== '' && $this->box()->decrypt($stored) === null;
    }

    /** @return array{id:string,secret:string}|null null when the provider is off or incomplete */
    public function credentials(string $code): ?array
    {
        if (SocialProviders::get($code) === null || $this->get($code, 'enabled') !== '1') {
            return null;
        }

        $id = $this->get($code, 'client_id');
        $stored = $this->get($code, 'client_secret');
        $secret = $stored !== '' ? $this->box()->decrypt($stored) : null;

        return $id !== '' && $secret !== null && $secret !== '' ? ['id' => $id, 'secret' => $secret] : null;
    }

    /** @return string[] codes of the providers that work now (the login and register pages show a button for each) */
    public function enabled(): array
    {
        return array_values(array_filter(array_keys(SocialProviders::all()), fn (string $code): bool => $this->credentials($code) !== null));
    }

    private function get(string $code, string $key): string
    {
        return (string) ($this->settings->get(self::PREFIX . $code . '.' . $key) ?? '');
    }

    private function box(): SecretBox
    {
        return new SecretBox((string) (Application::getInstance()->getConfig('app.key') ?? ''));
    }
}
