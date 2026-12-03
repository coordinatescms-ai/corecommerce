<?php

namespace App\Support;

use App\Services\LocalizationSettingsService;

/**
 * Which language a request uses. Priority: the language set by the administrator, then (only when the
 * administrator allows it) the visitor's own choice stored in the cookie.
 * The admin panel always honours the signed-in person's own choice.
 */
class LocalePolicy
{
    private ?array $values = null;

    public function __construct(private LocalizationSettingsService $settings, private string $fallback)
    {
    }

    public function defaultLocale(): string
    {
        return $this->values()['default_locale'];
    }

    /** @return string[] languages offered to visitors */
    public function choices(): array
    {
        return $this->values()['locales'];
    }

    public function adminOnly(): bool
    {
        return $this->values()['admin_only'];
    }

    /** Whether the public header offers a language menu. */
    public function canChoose(): bool
    {
        return !$this->adminOnly() && count($this->choices()) > 1;
    }

    /** Whether the visitor (or an admin: any supported language is allowed to them) may switch to $locale. */
    public function allows(string $locale, bool $isAdmin, array $supported): bool
    {
        return $isAdmin ? in_array($locale, $supported, true) : $this->canChoose() && in_array($locale, $this->choices(), true);
    }

    public function resolve(?string $cookie, bool $adminArea, array $supported): string
    {
        if ($cookie !== null && $cookie !== '') {
            if ($adminArea && in_array($cookie, $supported, true)) {
                return $cookie;
            }

            if (!$adminArea && $this->canChoose() && in_array($cookie, $this->choices(), true)) {
                return $cookie;
            }
        }

        return $this->defaultLocale();
    }

    /** @return array{default_locale: string, locales: string[], admin_only: bool} */
    private function values(): array
    {
        if ($this->values === null) {
            try {
                $this->values = $this->settings->formValues();
            } catch (\Throwable $e) {
                error_log($e->getMessage());
                $this->values = ['default_locale' => $this->fallback, 'locales' => [$this->fallback], 'admin_only' => false];
            }
        }

        return $this->values;
    }
}
