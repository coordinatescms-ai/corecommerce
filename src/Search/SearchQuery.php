<?php

namespace App\Search;

/**
 * A validated storefront search request. Everything the visitor controls is normalised here ONCE
 * (length, control characters, number of words, sort whitelist), so the engines below can trust it.
 */
final class SearchQuery
{
    public const MAX_LENGTH = 100;
    public const MAX_TERMS = 6;
    public const MIN_LENGTH = 2;
    public const MAX_PAGE = 500;
    public const SORTS = ['relevance', 'newest', 'price_asc', 'price_desc', 'name'];

    /** @param string[] $terms */
    private function __construct(
        public readonly string $text,
        public readonly array $terms,
        public readonly int $page,
        public readonly string $sort,
        public readonly int $categoryId
    ) {
    }

    /** @param array<mixed> $input usually $_GET */
    public static function fromArray(array $input): self
    {
        $text = self::normalise($input['q'] ?? '');
        $terms = $text === '' ? [] : array_slice(explode(' ', $text), 0, self::MAX_TERMS);
        $sort = is_string($input['sort'] ?? null) && in_array($input['sort'], self::SORTS, true) ? $input['sort'] : 'relevance';
        $page = is_scalar($input['page'] ?? null) ? (int) $input['page'] : 1;
        $category = is_scalar($input['category'] ?? null) && ctype_digit((string) $input['category']) ? (int) $input['category'] : 0;

        return new self(implode(' ', $terms), $terms, max(1, min(self::MAX_PAGE, $page)), $sort, $category > 0 && $category < PHP_INT_MAX ? $category : 0);
    }

    public static function normalise(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        $value = preg_replace('/[\p{C}\s]+/u', ' ', $value) ?? '';
        $value = trim($value);

        if (mb_strlen($value) > self::MAX_LENGTH) {
            $value = trim(mb_substr($value, 0, self::MAX_LENGTH));
        }

        return $value;
    }

    /** Too short to search (one letter would match almost the whole catalog). */
    public function isSearchable(): bool
    {
        return mb_strlen(str_replace(' ', '', $this->text)) >= self::MIN_LENGTH;
    }
}
