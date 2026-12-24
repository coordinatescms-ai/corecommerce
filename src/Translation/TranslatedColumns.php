<?php

declare(strict_types=1);

namespace App\Translation;

use CoreCommerce\Core\Database\Connection;

/**
 * The pieces of a raw SQL query that read the translated text of one kind of record:
 *
 *   $t = $sql->for(TranslationSchema::PRODUCT, 'p', 'pt');
 *   "SELECT {$t->col('name')} AS name FROM products p {$t->join()} WHERE ..."
 *
 * Without a language (admin panel, main language) join() is empty and col() is the plain column of the original table, so
 * a query is written once and works in both cases. With a language, col() takes the translated field when it is not
 * empty and the main language otherwise. The language is checked against the language code pattern and aliases against a
 * strict pattern, so nothing a visitor sends can reach the SQL text.
 */
final class TranslatedColumns
{
    private const ALIAS = '/^[a-z][a-z0-9_]{0,15}$/';

    public function __construct(private string $entity, private string $baseAlias, private string $transAlias, private ?string $locale)
    {
        TranslationSchema::definition($entity);

        if (preg_match(self::ALIAS, $baseAlias) !== 1 || preg_match(self::ALIAS, $transAlias) !== 1 || $baseAlias === $transAlias) {
            throw new \InvalidArgumentException('Invalid table alias.');
        }

        if ($locale !== null && !TranslationSchema::isLocale($locale)) {
            throw new \InvalidArgumentException('Invalid language code.');
        }
    }

    /** The LEFT JOIN to the translations of the visitor's language, or an empty string when nothing is translated. */
    public function join(): string
    {
        if ($this->locale === null) {
            return '';
        }

        $def = TranslationSchema::definition($this->entity);

        return ' LEFT JOIN ' . Connection::getQuotedTableName($def['translations']) . ' ' . $this->transAlias
            . ' ON ' . $this->transAlias . '.' . $def['key'] . ' = ' . $this->baseAlias . '.id'
            . " AND {$this->transAlias}.locale = '" . $this->locale . "' ";
    }

    /** The SQL expression of a translatable field. */
    public function col(string $field): string
    {
        if (!in_array($field, TranslationSchema::fields($this->entity), true)) {
            throw new \InvalidArgumentException('Unknown translatable field: ' . substr($field, 0, 40));
        }

        $base = $this->baseAlias . '.' . $field;

        return $this->locale === null ? $base : "COALESCE(NULLIF({$this->transAlias}.{$field}, ''), {$base})";
    }

    public function locale(): ?string
    {
        return $this->locale;
    }
}
