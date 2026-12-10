<?php

namespace App\Admin\Controllers;

use App\Mail\MailConfig;
use App\Services\ContactsSettingsService;
use App\Services\MailSettingsService;
use App\Services\CurrencyService;
use App\Services\CurrencySwitchService;
use App\Services\GeneralSettingsService;
use App\Services\LanguagePackInstaller;
use App\Services\LocalizationSettingsService;
use App\Services\SeoSettingsService;
use App\Support\MeasureUnits;
use App\Support\CurrencyFormat;
use App\Services\MediaSettings;
use App\Services\MediaSettingsService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

class SettingsController extends BaseController
{
    public function index()
    {
        $this->redirect('/admin/settings/general');
    }

    public function general()
    {
        $this->generalPage($this->generalSettings()->formValues());
    }

    public function saveGeneral()
    {
        $result = $this->generalSettings()->save($this->request()->post->all(), $this->request()->files->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->generalPage($result['values'], $result['errors'], $result['params']);

            return;
        }

        Flash::add('success', 'flash_general_saved');
        $this->redirect('/admin/settings/general');
    }

    public function saveLocalization()
    {
        $result = $this->make(LocalizationSettingsService::class)->save($this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->generalPage($this->generalSettings()->formValues(), [], [], null, [], ['localization' => $result]);

            return;
        }

        Flash::add('success', 'flash_localization_saved');
        $this->redirect('/admin/settings/general#general-localization');
    }

    public function uploadLanguagePack()
    {
        $file = $this->request()->files->get('language_pack');
        $error = null;

        if (!is_array($file) || !isset($file['error']) || is_array($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            $error = ['error_language_pack_missing', []];
        } elseif ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || (int) $file['size'] > LanguagePackInstaller::MAX_UPLOAD) {
            $error = ['error_language_pack_size', ['size' => (int) (LanguagePackInstaller::MAX_UPLOAD / 1048576)]];
        } elseif ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            $error = ['error_language_pack_failed', []];
        } elseif (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'zip') {
            $error = ['error_language_pack_zip_invalid', []];
        }

        if ($error === null) {
            $result = $this->languagePacks()->install((string) $file['tmp_name']);

            if ($result['ok']) {
                Flash::add('success', $result['updated'] ? 'flash_language_pack_updated' : 'flash_language_pack_installed');
                $this->redirect('/admin/settings/general#general-localization');

                return;
            }

            $error = [(string) $result['error'], $result['params']];
        }

        http_response_code(422);
        $this->generalPage($this->generalSettings()->formValues(), [], [], null, [], ['language_pack' => ['key' => $error[0], 'params' => $error[1]]]);
    }

    public function deleteLanguagePack($code)
    {
        $code = (string) $code;
        $settings = $this->make(LocalizationSettingsService::class)->formValues();
        $inUse = in_array($code, (array) ($settings['locales'] ?? []), true) || $code === ($settings['default_locale'] ?? '');

        if ($inUse) {
            http_response_code(422);
            $this->generalPage($this->generalSettings()->formValues(), [], [], null, [], ['language_pack' => ['key' => 'error_language_pack_in_use', 'params' => []]]);

            return;
        }

        $result = $this->languagePacks()->remove($code);

        if (!$result['ok']) {
            http_response_code(422);
            $this->generalPage($this->generalSettings()->formValues(), [], [], null, [], ['language_pack' => ['key' => (string) $result['error'], 'params' => $result['params']]]);

            return;
        }

        Flash::add('success', 'flash_language_pack_deleted');
        $this->redirect('/admin/settings/general#general-localization');
    }

    private function languagePacks(): LanguagePackInstaller
    {
        $configured = (array) \CoreCommerce\Core\Application::getInstance()->getConfig('i18n.locales');

        return new LanguagePackInstaller(BASE_PATH, array_map('strval', array_keys($configured)), STORAGE_PATH . DIRECTORY_SEPARATOR . 'tmp');
    }

    public function saveContacts()
    {
        $result = $this->make(ContactsSettingsService::class)->save($this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->generalPage($this->generalSettings()->formValues(), [], [], null, [], ['contacts' => $result]);

            return;
        }

        Flash::add('success', 'flash_contacts_saved');
        $this->redirect('/admin/settings/general#general-contacts');
    }

    public function saveMail()
    {
        $result = $this->make(MailSettingsService::class)->save($this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->generalPage($this->generalSettings()->formValues(), [], [], null, [], ['mail' => $result]);

            return;
        }

        Flash::add('success', 'flash_mail_saved');
        $this->redirect('/admin/settings/general#general-mail');
    }

    public function saveSocial()
    {
        $result = $this->make(\App\Social\SocialSettingsService::class)->save($this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->generalPage($this->generalSettings()->formValues(), [], [], null, [], ['social' => $result]);

            return;
        }

        Flash::add('success', 'flash_social_saved');
        $this->redirect('/admin/settings/general#general-social');
    }

    public function saveSeo()
    {
        $result = $this->make(SeoSettingsService::class)->save($this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->generalPage($this->generalSettings()->formValues(), [], [], null, [], ['seo' => $result]);

            return;
        }

        Flash::add('success', 'flash_seo_saved');
        $this->redirect('/admin/settings/general#general-seo');
    }

    /** Step 1 of switching the shop currency: checks the input and shows what will happen. */
    public function switchCurrency()
    {
        $result = $this->currencySwitch()->prepare($this->request()->post->all());

        if (!$result['ok']) {
            http_response_code(422);
            $this->generalPage($this->generalSettings()->formValues(), [], [], $result['values'], $result['errors']);

            return;
        }

        $this->view('admin/settings/currency_confirm', [
            'user' => Auth::user(),
            'active_tab' => 'general',
            'plan' => $result['plan'],
            'values' => $result['values'],
        ]);
    }

    /** Step 2: the confirmed switch. */
    public function applyCurrency()
    {
        try {
            $this->currencySwitch()->apply($this->request()->post->all(), Auth::id());
        } catch (\RuntimeException $e) {
            Flash::add('error', str_starts_with($e->getMessage(), 'error_') ? $e->getMessage() : 'error_currency_apply_failed');
            $this->redirect('/admin/settings/general');

            return;
        }

        Flash::add('success', 'flash_currency_switched');
        $this->redirect('/admin/settings/general');
    }

    /** @return list<array{code: string, label: string}> the languages added as packs, which can be deleted */
    private function languagePackList($locales): array
    {
        $list = [];

        foreach ($this->languagePacks()->installed() as $code => $settings) {
            $list[] = ['code' => (string) $code, 'label' => $locales->getLocaleFlag((string) $code) . ' ' . $locales->getLocaleNativeName((string) $code)];
        }

        return $list;
    }

    private function generalPage(array $values, array $errors = [], array $params = [], ?array $switch = null, array $switchErrors = [], array $failed = []): void
    {
        $translator = $this->make('translator');
        $currencies = $this->make(CurrencyService::class);
        $current = $currencies->current();
        $targets = [];

        foreach ($currencies->active() as $code => $format) {
            if ($code !== $current->code) {
                $targets[] = ['value' => $code, 'label' => $code . ' — ' . $format->name . ' (' . $format->symbol . ')'];
            }
        }

        $options = fn (array $keys, string $prefix): array => array_map(
            fn (string $key): array => ['value' => $key, 'label' => $translator->trans($prefix . $key)],
            array_keys($keys)
        );

        $localization = $this->make(LocalizationSettingsService::class);
        $locales = $this->make('locale');
        $localeOptions = [];

        foreach ($locales->getSupportedLocales() as $code) {
            $localeOptions[] = ['value' => $code, 'label' => $locales->getLocaleFlag($code) . ' ' . $locales->getLocaleNativeName($code)];
        }

        $unitOptions = fn (array $units): array => array_map(fn (string $u): array => ['value' => $u, 'label' => $translator->trans('unit_' . $u)], array_keys($units));
        $zones = array_map(fn (string $z): array => ['value' => $z, 'label' => $z], LocalizationSettingsService::timezones());

        $seoLocales = [];

        foreach ($this->make(SeoSettingsService::class)->locales() as $code) {
            $seoLocales[$code] = $locales->getLocaleFlag($code) . ' ' . $locales->getLocaleNativeName($code);
        }

        $seoPages = [];

        foreach (SeoSettingsService::pages() as $page) {
            $seoPages[] = [
                'key' => $page,
                'masks' => SeoSettingsService::masksOf($page),
                'default_title' => SeoSettingsService::defaultOf($page, 'title'),
                'default_description' => SeoSettingsService::defaultOf($page, 'description'),
            ];
        }

        $this->view('admin/settings/general', [
            'loc_values' => $failed['localization']['values'] ?? $localization->formValues(),
            'loc_errors' => $failed['localization']['errors'] ?? [],
            'locale_options' => $localeOptions,
            'language_packs' => $this->languagePackList($locales),
            'pack_error' => $failed['language_pack'] ?? null,
            'zip_available' => class_exists(\ZipArchive::class),
            'pack_max_mb' => (int) (LanguagePackInstaller::MAX_UPLOAD / 1048576),
            'timezone_options' => $zones,
            'weight_options' => $unitOptions(MeasureUnits::WEIGHT),
            'dimension_options' => $unitOptions(MeasureUnits::DIMENSION),
            'seo_title_max' => SeoSettingsService::TITLE_MAX,
            'seo_description_max' => SeoSettingsService::DESCRIPTION_MAX,
            'seo_values' => $failed['seo']['values'] ?? $this->make(SeoSettingsService::class)->formValues(),
            'seo_errors' => $failed['seo']['errors'] ?? [],
            'seo_params' => $failed['seo']['params'] ?? [],
            'seo_pages' => $seoPages,
            'seo_locales' => $seoLocales,
            'contacts_values' => $failed['contacts']['values'] ?? $this->make(ContactsSettingsService::class)->formValues(),
            'contacts_errors' => $failed['contacts']['errors'] ?? [],
            'contacts_params' => $failed['contacts']['params'] ?? [],
            'mail_values' => $failed['mail']['values'] ?? $this->make(MailSettingsService::class)->formValues(),
            'mail_errors' => $failed['mail']['errors'] ?? [],
            'mail_params' => $failed['mail']['params'] ?? [],
            'mail_password_unreadable' => $this->make(MailSettingsService::class)->passwordUnreadable(),
            'mail_encryptions' => array_map(fn (string $key): array => ['value' => $key, 'label' => $translator->trans('mail_encryption_' . $key)], MailConfig::ENCRYPTIONS),
            'mail_max' => ['host' => MailSettingsService::HOST_MAX, 'username' => MailSettingsService::USERNAME_MAX, 'password' => MailSettingsService::PASSWORD_MAX, 'email' => MailSettingsService::EMAIL_MAX, 'name' => MailSettingsService::NAME_MAX],
            'social_values' => $failed['social']['values'] ?? $this->make(\App\Social\SocialSettingsService::class)->formValues(),
            'social_errors' => $failed['social']['errors'] ?? [],
            'social_unreadable' => array_filter(array_map(fn (string $c): bool => $this->make(\App\Social\SocialSettingsService::class)->secretUnreadable($c), array_combine(array_keys(\App\Social\SocialProviders::all()), array_keys(\App\Social\SocialProviders::all())))),
            'social_max' => ['id' => \App\Social\SocialSettingsService::ID_MAX, 'secret' => \App\Social\SocialSettingsService::SECRET_MAX],
            'socials' => ContactsSettingsService::SOCIALS,
            'contacts_max' => ContactsSettingsService::MAX,
            'user' => Auth::user(),
            'active_tab' => 'general',
            'currency_now' => $current,
            'currency_positions' => $options(array_flip(CurrencyFormat::POSITIONS), 'currency_position_'),
            'currency_decimals' => $options(CurrencyFormat::DECIMALS, 'currency_decimal_'),
            'currency_thousands' => $options(CurrencyFormat::THOUSANDS, 'currency_thousands_'),
            'currency_digits' => $options(array_flip(array_map('strval', range(0, CurrencyFormat::MAX_DECIMALS))), 'currency_digits_'),
            'currency_targets' => $targets,
            'switch' => $switch ?? $this->currencySwitch()->formValues(),
            'switch_errors' => $switchErrors,
            'values' => $values,
            'errors' => $errors,
            'params' => $params,
            'files' => GeneralSettingsService::fileRules(),
            'limits' => [
                'name' => GeneralSettingsService::NAME_MAX,
                'legal_name' => GeneralSettingsService::LEGAL_NAME_MAX,
                'slogan' => GeneralSettingsService::SLOGAN_MAX,
                'copyright' => GeneralSettingsService::COPYRIGHT_MAX,
                'site_url' => GeneralSettingsService::SITE_URL_MAX,
                'maintenance_message' => GeneralSettingsService::MAINTENANCE_MESSAGE_MAX,
                'phone_mask' => GeneralSettingsService::PHONE_MASK_MAX,
            ],
        ]);
    }

    private function currencySwitch(): CurrencySwitchService
    {
        return $this->make(CurrencySwitchService::class);
    }

    private function generalSettings(): GeneralSettingsService
    {
        return $this->make(GeneralSettingsService::class);
    }

    public function media()
    {
        $this->mediaPage($this->mediaSettings()->formValues());
    }

    public function saveMedia()
    {
        $result = $this->mediaSettings()->save($this->request()->post->all(), $this->request()->files->get('watermark_logo'));

        if (!$result['saved']) {
            http_response_code(422);
            $this->mediaPage($result['values'], $result['errors']);

            return;
        }

        Flash::add('success', 'flash_media_saved');
        $this->redirect('/admin/settings/media');
    }

    private function mediaPage(array $values, array $errors = []): void
    {
        $translator = $this->make('translator');
        $positions = [];

        foreach (MediaSettings::POSITIONS as $position) {
            $positions[] = ['value' => $position, 'label' => $translator->trans('media_position_' . str_replace('-', '_', $position))];
        }

        $this->view('admin/settings/media', [
            'user' => Auth::user(),
            'active_tab' => 'media',
            'values' => $values,
            'errors' => $errors,
            'positions' => $positions,
            'ranges' => MediaSettingsService::SIZE_RANGES,
            'rules' => [
                'quality_min' => MediaSettingsService::QUALITY_MIN,
                'quality_max' => MediaSettingsService::QUALITY_MAX,
                'logo_max_bytes' => MediaSettingsService::LOGO_MAX_BYTES,
                'logo_max_mb' => MediaSettingsService::LOGO_MAX_BYTES / 1048576,
                'logo_max_side' => MediaSettingsService::LOGO_MAX_SIDE,
            ],
        ]);
    }

    private function mediaSettings(): MediaSettingsService
    {
        return $this->make(MediaSettingsService::class);
    }
}
