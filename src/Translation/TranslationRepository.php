<?php

declare(strict_types=1);

namespace App\Translation;

use CoreCommerce\Core\Database\ColumnValidator;
use CoreCommerce\Core\Database\Connection;

/**
 * Reads and writes the rows of the translation tables. Only tables and fields of TranslationSchema are ever used in SQL;
 * values are always bound parameters.
 *
 * save() does not open a transaction: it joins the one of the caller, so a product and its translations are saved together.
 */
final class TranslationRepository
{
    /** @var array<string, array<string, array<int, array<string, string>>>> entity => language => id => fields, kept for the request */
    private array $memo = [];

    public function __construct(private ?\PDO $pdo = null)
    {
    }

    /**
     * Every saved translation of one record, for the admin form.
     *
     * @return array<string, array<string, ?string>> language => field => text
     */
    public function find(string $entity, int $id): array
    {
        $def = TranslationSchema::definition($entity);
        $columns = implode(', ', array_map(fn (string $f): string => $this->column($f), array_keys($def['fields'])));
        $stmt = $this->pdo()->prepare('SELECT `locale`, ' . $columns . ' FROM ' . Connection::getQuotedTableName($def['translations']) . ' WHERE ' . $this->column($def['key']) . ' = ?');
        $stmt->execute([$id]);
        $result = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $locale = (string) $row['locale'];
            unset($row['locale']);
            $result[$locale] = array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v, $row);
        }

        return $result;
    }

    /**
     * Every saved translation of many records, for admin lists (one query per 1000 records).
     *
     * @param int[] $ids
     * @return array<int, array<string, array<string, ?string>>> id => language => field => text
     */
    public function findAll(string $entity, array $ids): array
    {
        $def = TranslationSchema::definition($entity);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        $columns = implode(', ', array_map(fn (string $f): string => $this->column($f), array_keys($def['fields'])));
        $key = $this->column($def['key']);
        $result = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            $stmt = $this->pdo()->prepare(
                'SELECT ' . $key . ' AS owner_id, `locale`, ' . $columns . ' FROM ' . Connection::getQuotedTableName($def['translations'])
                . ' WHERE ' . $key . ' IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')'
            );
            $stmt->execute($chunk);

            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $id = (int) $row['owner_id'];
                $locale = (string) $row['locale'];
                unset($row['owner_id'], $row['locale']);
                $result[$id][$locale] = array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v, $row);
            }
        }

        return $result;
    }

    /**
     * The translated texts of many records in one language. Empty fields are left out, so a caller can fall back to the
     * main language field by field. Records without a translation are not in the result.
     *
     * @param int[] $ids
     * @return array<int, array<string, string>> id => field => text
     */
    public function findMany(string $entity, array $ids, string $locale): array
    {
        if (!TranslationSchema::isLocale($locale)) {
            return [];
        }

        $def = TranslationSchema::definition($entity);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        $missing = array_values(array_filter($ids, fn (int $id): bool => !isset($this->memo[$entity][$locale][$id])));

        if ($missing !== []) {
            $columns = implode(', ', array_map(fn (string $f): string => $this->column($f), array_keys($def['fields'])));
            $key = $this->column($def['key']);
            $stmt = $this->pdo()->prepare(
                'SELECT ' . $key . ' AS owner_id, ' . $columns . ' FROM ' . Connection::getQuotedTableName($def['translations'])
                . ' WHERE `locale` = ? AND ' . $key . ' IN (' . implode(',', array_fill(0, count($missing), '?')) . ')'
            );
            $stmt->execute(array_merge([$locale], $missing));

            foreach ($missing as $id) {
                $this->memo[$entity][$locale][$id] = [];
            }

            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $id = (int) $row['owner_id'];
                unset($row['owner_id']);

                foreach ($row as $field => $value) {
                    if ($value !== null && $value !== '') {
                        $this->memo[$entity][$locale][$id][(string) $field] = (string) $value;
                    }
                }
            }
        }

        $result = [];

        foreach ($ids as $id) {
            if (($this->memo[$entity][$locale][$id] ?? []) !== []) {
                $result[$id] = $this->memo[$entity][$locale][$id];
            }
        }

        return $result;
    }

    /**
     * Saves the translations of one record. A language whose fields are all empty is removed; a language that is not in
     * $rows is left as it is (its language may be switched off for now, its texts must survive).
     *
     * @param array<string, array<string, ?string>> $rows language => field => text or null (as TranslationInput::clean returns)
     */
    public function save(string $entity, int $id, array $rows): void
    {
        $def = TranslationSchema::definition($entity);
        $table = Connection::getQuotedTableName($def['translations']);
        $key = $this->column($def['key']);
        $fields = array_keys($def['fields']);

        foreach ($rows as $locale => $values) {
            $locale = (string) $locale;

            if (!TranslationSchema::isLocale($locale)) {
                continue;
            }

            $filled = [];

            foreach ($fields as $field) {
                $text = $values[$field] ?? null;
                $filled[$field] = is_string($text) && $text !== '' ? $text : null;
            }

            if (array_filter($filled, static fn (?string $v): bool => $v !== null) === []) {
                $this->pdo()->prepare('DELETE FROM ' . $table . ' WHERE ' . $key . ' = ? AND `locale` = ?')->execute([$id, $locale]);

                continue;
            }

            $columns = array_map(fn (string $f): string => $this->column($f), $fields);
            $this->pdo()->prepare(
                'INSERT INTO ' . $table . ' (' . $key . ', `locale`, ' . implode(', ', $columns) . ') VALUES (?, ?, ' . implode(', ', array_fill(0, count($fields), '?')) . ')'
                . ' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c): string => $c . ' = VALUES(' . $c . ')', $columns))
            )->execute(array_merge([$id, $locale], array_values($filled)));
        }

        unset($this->memo[$entity]);
    }

    private function column(string $name): string
    {
        return ColumnValidator::quoteIdentifier($name);
    }

    private function pdo(): \PDO
    {
        return $this->pdo ??= Connection::getInstance();
    }
}
