<?php

declare(strict_types=1);

namespace App\Translation;

use App\Support\LocalePolicy;
use CoreCommerce\Core\I18n\LocaleManager;

/**
 * Everything an admin form needs to edit the translations of one record: the languages to offer (the languages the shop
 * offers to visitors, except the main one), the cleaning of the posted texts, the stored texts and saving.
 */
final class TranslationForm
{
    public function __construct(
        private TranslationRepository $repository,
        private TranslationInput $input,
        private LocalePolicy $policy,
        private LocaleManager $locales
    ) {
    }

    /** @return array<int, array{code: string, label: string}> languages that can be translated into, in the order of the shop settings */
    public function languages(): array
    {
        $main = $this->policy->defaultLocale();
        $result = [];

        foreach ($this->policy->choices() as $code) {
            if ($code !== $main && TranslationSchema::isLocale($code)) {
                $result[] = ['code' => $code, 'label' => trim($this->locales->getLocaleFlag($code) . ' ' . $this->locales->getLocaleNativeName($code))];
            }
        }

        return $result;
    }

    /**
     * @param mixed $posted the "translations" part of the request
     * @return array{rows: array<string, array<string, ?string>>, errors: array<string, array{code: string, params: array<string, int|string>}>}
     */
    public function clean(string $entity, mixed $posted): array
    {
        if (!is_array($posted)) {
            return ['rows' => [], 'errors' => []];
        }

        return $this->input->clean($entity, $posted, array_column($this->languages(), 'code'), $this->policy->defaultLocale());
    }

    /**
     * The saved texts of a record, only for the languages the form offers.
     *
     * @return array<string, array<string, ?string>>
     */
    public function stored(string $entity, int $id): array
    {
        $codes = array_column($this->languages(), 'code');

        return array_intersect_key($this->repository->find($entity, $id), array_flip($codes));
    }

    /**
     * The saved texts of many records (a list with a translation form in every row), only for the languages the form offers.
     *
     * @param int[] $ids
     * @return array<int, array<string, array<string, ?string>>> id => language => field => text
     */
    public function storedMany(string $entity, array $ids): array
    {
        $flip = array_flip(array_column($this->languages(), 'code'));
        $result = [];

        foreach ($this->repository->findAll($entity, $ids) as $id => $rows) {
            $result[$id] = array_intersect_key($rows, $flip);
        }

        return $result;
    }

    /** @param array<string, array<string, ?string>> $rows as clean() returns them */
    public function save(string $entity, int $id, array $rows): void
    {
        $this->repository->save($entity, $id, $rows);
    }
}
