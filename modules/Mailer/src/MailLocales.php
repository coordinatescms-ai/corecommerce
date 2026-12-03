<?php

declare(strict_types=1);

namespace Modules\Mailer;

use App\Mail\MailTemplateCatalog;
use App\Services\LocalizationSettingsService;
use App\Services\SettingsService;
use CoreCommerce\Core\Application;

/**
 * Which languages the Mailer works in, and which language a letter really goes out in.
 *
 *  - shop(): the languages of the SHOP (Settings → General → Localization), not every language folder the core happens to have.
 *    The letter editor, the campaign form and so on offer only these.
 *  - pick(): the language of one letter. The wanted one (the recipient's) when the texts for it exist; otherwise the shop's default
 *    language; otherwise English. A letter never goes out empty or with a raw translation key.
 *  - a language is "usable" for a kind of letter when the core/module texts for it exist, or the administrator saved an own text
 *    for it (Mailer → Letter texts).
 */
class MailLocales
{
    public const FALLBACK = 'en';
    /** Texts every marketing letter needs besides its own body (lead, unsubscribe label, footer). */
    public const NEWSLETTER_KEYS = ['newsletter_mail_lead', 'newsletter_mail_unsub_label', 'newsletter_mail_footer'];

    /** @var array{default_locale?:string,locales?:string[]}|null */
    private ?array $values = null;

    /** @return list<string> every language the core knows (a folder in src/lang) */
    public function supported(): array
    {
        return array_values(array_map('strval', Application::getInstance()->make('locale')->getSupportedLocales()));
    }

    /** @return list<string> the languages of the shop, the default one first */
    public function shop(): array
    {
        $supported = $this->supported();
        $values = $this->values();
        $shop = array_values(array_intersect($supported, $values['locales'] ?? []));
        $default = $this->defaultLocale();

        if ($shop === []) {
            $shop = $supported;
        }

        if (!in_array($default, $shop, true)) {
            $shop[] = $default;
        }

        usort($shop, static fn (string $a, string $b): int => ($b === $default) <=> ($a === $default));

        return $shop;
    }

    public function defaultLocale(): string
    {
        $supported = $this->supported();
        $default = $this->values()['default_locale'] ?? null;

        if (is_string($default) && in_array($default, $supported, true)) {
            return $default;
        }

        $core = (string) Application::getInstance()->make('locale')->getDefaultLocale();

        return in_array($core, $supported, true) ? $core : ($supported[0] ?? self::FALLBACK);
    }

    /** The translation keys a kind of letter needs ($code = a MailTemplateCatalog code); without a code: all of them. @return list<string> */
    public function keysFor(?string $code = null): array
    {
        $catalog = MailTemplateCatalog::all();

        if ($code !== null) {
            return isset($catalog[$code]) ? [$catalog[$code]['subject'], $catalog[$code]['body']] : [];
        }

        $keys = self::NEWSLETTER_KEYS;

        foreach ($catalog as $entry) {
            $keys[] = $entry['subject'];
            $keys[] = $entry['body'];
        }

        return $keys;
    }

    /** Are the texts for all of $keys there in $locale? */
    public function hasTexts(string $locale, array $keys): bool
    {
        return $this->missing($locale, $keys) === [];
    }

    /** @return list<string> the keys that have no text in $locale */
    public function missing(string $locale, array $keys): array
    {
        $translator = Application::getInstance()->make('translator');
        $missing = [];

        foreach ($keys as $key) {
            if ($translator->trans($key, [], $locale) === $key) {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /** Can a letter of this kind be written in $locale: its texts exist, or the administrator saved an own text for it. */
    public function usable(string $locale, ?string $code, array $keys): bool
    {
        if (!in_array($locale, $this->supported(), true)) {
            return false;
        }

        if ($this->hasTexts($locale, $keys)) {
            return true;
        }

        return $code !== null && Application::getInstance()->make(MailTemplates::class)->find($code, $locale) !== null;
    }

    /** The language one letter goes out in: wanted → the shop's default → English → whatever works. */
    public function pick(?string $wanted, array $keys, ?string $code = null): string
    {
        foreach ([$wanted, $this->defaultLocale(), self::FALLBACK] as $candidate) {
            if (is_string($candidate) && $candidate !== '' && $this->usable($candidate, $code, $keys)) {
                return $candidate;
            }
        }

        foreach ($this->supported() as $candidate) {
            if ($this->usable($candidate, $code, $keys)) {
                return $candidate;
            }
        }

        return $this->defaultLocale();
    }

    /** Does the module itself have its texts (public pages: confirm / unsubscribe) in $locale? */
    public function moduleHas(string $locale): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,10}$/', $locale) === 1 && is_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lang' . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . 'messages.php');
    }

    /**
     * Public pages: when the visitor's language has no module texts, the page is shown in the shop's default language
     * (or English) instead of raw keys.
     */
    public function ensurePageLanguage(): void
    {
        $translator = Application::getInstance()->make('translator');

        if ($this->moduleHas((string) $translator->getLocale())) {
            return;
        }

        foreach ([$this->defaultLocale(), self::FALLBACK] as $candidate) {
            if ($this->moduleHas($candidate)) {
                $translator->setLocale($candidate);
                Application::getInstance()->make('locale')->setLocale($candidate);   // the page's <lang> attribute and date formats follow

                return;
            }
        }
    }

    /** @return array{default_locale?:string,locales?:string[]} */
    private function values(): array
    {
        if ($this->values === null) {
            try {
                $app = Application::getInstance();
                $service = new LocalizationSettingsService($app->make(SettingsService::class), $app->make('locale'), (string) $app->getConfig('app.timezone'));
                $this->values = $service->formValues();
            } catch (\Throwable $e) {
                error_log('The shop languages could not be read, every language is offered: ' . $e->getMessage());
                $this->values = [];
            }
        }

        return $this->values;
    }
}
