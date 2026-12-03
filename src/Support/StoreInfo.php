<?php

namespace App\Support;

use App\Services\GeneralSettingsService;
use App\Services\SettingsService;

/**
 * Read-only view of the "General" settings for the templates (Twig global `store`).
 * Reads lazily: the settings table is queried on first use.
 */
class StoreInfo
{
    public function __construct(private SettingsService $settings, private string $fallbackName)
    {
    }

    public function getName(): string
    {
        $name = $this->value('store_name');

        return $name !== null && $name !== '' ? $name : $this->fallbackName;
    }

    public function getLegalName(): ?string
    {
        return $this->value('legal_name');
    }

    public function getSlogan(): ?string
    {
        return $this->value('slogan');
    }

    /** Footer text; "{year}" is replaced by the current year. Null when not set. */
    public function getCopyright(): ?string
    {
        $text = $this->value('copyright');

        return $text !== null && $text !== '' ? str_replace('{year}', date('Y'), $text) : null;
    }

    /** Site URL without a trailing slash (sitemap, payment webhooks, SEO); null when not set. */
    public function getSiteUrl(): ?string
    {
        $url = $this->value('site_url');

        return $url !== null && GeneralSettingsService::isValidSiteUrl($url) ? $url : null;
    }

    /** Text shown on the maintenance page; null = the default text. */
    public function getMaintenanceMessage(): ?string
    {
        $text = $this->value('maintenance_message');

        return $text !== null && $text !== '' ? $text : null;
    }

    /** development | release | maintenance */
    public function mode(): string
    {
        return StoreMode::normalize($this->value('status'));
    }

    public function isMaintenance(): bool
    {
        return $this->mode() === StoreMode::MAINTENANCE;
    }

    public function isDevelopment(): bool
    {
        return $this->mode() === StoreMode::DEVELOPMENT;
    }

    /** Visitors see a stub page instead of the shop (administrators always get in). */
    public function closedToVisitors(): bool
    {
        return $this->mode() !== StoreMode::RELEASE;
    }

    public function getPhoneMask(): ?string
    {
        $mask = $this->value('phone_mask');

        return $mask !== null && GeneralSettingsService::isValidMask($mask) ? $mask : null;
    }

    /** The mask of a country: its own line of "Masks by country", otherwise the general mask; null = no mask is set. */
    public function phoneMaskFor(string $country): ?string
    {
        return $this->getPhoneMasks()[strtoupper($country)] ?? $this->getPhoneMask();
    }

    /** @return array<string,string> country code => mask */
    public function getPhoneMasks(): array
    {
        $masks = [];

        foreach (preg_split('/\R/', (string) $this->value('phone_masks')) ?: [] as $line) {
            if (preg_match('/^([A-Z]{2})=(.+)$/', trim($line), $m) && GeneralSettingsService::isValidMask($m[2])) {
                $masks[$m[1]] = $m[2];
            }
        }

        return $masks;
    }

    /**
     * Contacts for the footer / contact page. Every key is always present (null = not set).
     *
     * @return array{phone: ?string, phone_href: ?string, email: ?string, address: ?string, hours: ?string, socials: array<string,string>, has_any: bool}
     */
    public function getContacts(): array
    {
        $get = fn (string $key): ?string => ($v = $this->settings->get(\App\Services\ContactsSettingsService::PREFIX . $key)) !== null && $v !== '' ? $v : null;
        $phone = $get('phone');
        $socials = [];

        foreach (\App\Services\ContactsSettingsService::SOCIALS as $social) {
            $url = $get('social_' . $social);

            if ($url !== null && \App\Services\ContactsSettingsService::isHttpsUrl($url)) {
                $socials[$social] = $url;
            }
        }

        $contacts = [
            'phone' => $phone,
            'phone_href' => $phone !== null ? preg_replace('/[^0-9+]/', '', $phone) : null,
            'email' => $get('email'),
            'address' => $get('address'),
            'hours' => $get('hours'),
            'socials' => $socials,
        ];
        $contacts['has_any'] = $phone !== null || $contacts['email'] !== null || $contacts['address'] !== null || $contacts['hours'] !== null || $socials !== [];

        return $contacts;
    }

    public function getFaviconUrl(): ?string
    {
        return $this->fileUrl('favicon');
    }

    public function getFaviconType(): string
    {
        return str_ends_with((string) $this->value('favicon'), '.ico') ? 'image/x-icon' : 'image/png';
    }

    public function getAppleTouchIconUrl(): ?string
    {
        return $this->fileUrl('apple_touch_icon');
    }

    public function getAndroidIcon192Url(): ?string
    {
        return $this->fileUrl('android_icon_192');
    }

    public function getAndroidIcon512Url(): ?string
    {
        return $this->fileUrl('android_icon_512');
    }

    public function getLogoUrl(): ?string
    {
        return $this->fileUrl('logo');
    }

    public function getOgImageUrl(): ?string
    {
        return $this->fileUrl('og_image');
    }

    /** Absolute URL of a path of this site (for Open Graph): the configured site URL, otherwise based on the current request. */
    public function absoluteUrl(string $path): string
    {
        $site = $this->getSiteUrl();

        if ($site !== null) {
            return $site . $path;
        }

        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');

        if (!preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $host)) {
            return $path;
        }

        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

        return ($https ? 'https://' : 'http://') . $host . $path;
    }

    private function value(string $key): ?string
    {
        return $this->settings->get(GeneralSettingsService::PREFIX . $key);
    }

    /** Public URL of an uploaded file; null when not set or the stored value is not a valid path. */
    private function fileUrl(string $field): ?string
    {
        $path = $this->value($field);

        return $path !== null && GeneralSettingsService::isValidPath($field, $path) ? '/uploads/' . $path : null;
    }
}
