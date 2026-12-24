<?php

declare(strict_types=1);

namespace App\Translation;

/**
 * The language in which the catalogue texts are shown to the visitor of the storefront.
 *
 * locale() is the language whose translations must be applied, or null when nothing has to be translated: in the admin
 * panel (forms must always show and save the texts of the main language), when the visitor's language is the main
 * language of the shop, or when the language is not a valid code. The values are read when needed, not when the object
 * is created, because the language of the request is known only after the container is built.
 */
final class ContentLocale
{
    /**
     * @param \Closure(): string $current language of the request
     * @param \Closure(): string $default main language of the shop (the language of the texts in the original tables)
     * @param \Closure(): bool $inAdmin whether the request is in the admin panel
     */
    public function __construct(private \Closure $current, private \Closure $default, private \Closure $inAdmin)
    {
    }

    public function locale(): ?string
    {
        if (($this->inAdmin)()) {
            return null;
        }

        $current = ($this->current)();

        if ($current === ($this->default)() || !TranslationSchema::isLocale($current)) {
            return null;
        }

        return $current;
    }

    public function mainLocale(): string
    {
        return ($this->default)();
    }
}
