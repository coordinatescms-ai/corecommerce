<?php

declare(strict_types=1);

namespace App\Translation;

use CoreCommerce\Core\ORM\Model;

/**
 * Puts the translated texts on records that were already loaded (models or plain rows) for the storefront.
 *
 * Nothing happens when the request has no language to translate to (admin panel, main language), so the same code
 * serves both. A field with no translation keeps the text of the main language. Apply it only to records that are shown:
 * a model carrying translated texts must never be saved back.
 */
final class CatalogTranslator
{
    public function __construct(private TranslationRepository $repository, private ContentLocale $content)
    {
    }

    /**
     * @template T of Model
     * @param array<int, T> $models
     * @return array<int, T> the same models
     */
    public function models(string $entity, array $models, ?string $locale = null): array
    {
        $locale ??= $this->content->locale();

        if ($locale === null || $models === []) {
            return $models;
        }

        $fields = $this->repository->findMany($entity, array_map(static fn (Model $m): int => (int) $m->getAttribute($m::getPrimaryKey()), $models), $locale);

        foreach ($models as $model) {
            foreach ($fields[(int) $model->getAttribute($model::getPrimaryKey())] ?? [] as $field => $text) {
                $model->setAttribute($field, $text);
            }
        }

        return $models;
    }

    /** One model, or null. */
    public function model(string $entity, ?Model $model, ?string $locale = null): ?Model
    {
        if ($model !== null) {
            $this->models($entity, [$model], $locale);
        }

        return $model;
    }

    /**
     * Plain rows (arrays) that hold the id of a record and some of its texts.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, string> $map translatable field => key of the row that holds it, e.g. ['name' => 'name']
     * @param string $idKey key of the row that holds the id of the record
     * @return array<int, array<string, mixed>>
     */
    public function rows(string $entity, array $rows, array $map, string $idKey = 'id', ?string $locale = null): array
    {
        $locale ??= $this->content->locale();

        if ($locale === null || $rows === []) {
            return $rows;
        }

        $allowed = TranslationSchema::fields($entity);
        $ids = [];

        foreach ($rows as $row) {
            if (isset($row[$idKey])) {
                $ids[] = (int) $row[$idKey];
            }
        }

        $fields = $this->repository->findMany($entity, $ids, $locale);

        foreach ($rows as $i => $row) {
            foreach ($fields[(int) ($row[$idKey] ?? 0)] ?? [] as $field => $text) {
                if (isset($map[$field]) && in_array($field, $allowed, true)) {
                    $rows[$i][$map[$field]] = $text;
                }
            }
        }

        return $rows;
    }
}
