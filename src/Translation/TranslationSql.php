<?php

declare(strict_types=1);

namespace App\Translation;

/** Builds TranslatedColumns for the language of the current storefront request (see ContentLocale). */
final class TranslationSql
{
    public function __construct(private ContentLocale $content)
    {
    }

    /**
     * @param ?string $locale a language to use instead of the one of the request (price lists in a chosen language); null = the request's
     */
    public function for(string $entity, string $baseAlias, string $transAlias, ?string $locale = null): TranslatedColumns
    {
        return new TranslatedColumns($entity, $baseAlias, $transAlias, $locale ?? $this->content->locale());
    }
}
