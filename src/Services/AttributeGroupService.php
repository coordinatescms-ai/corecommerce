<?php

namespace App\Services;

use App\Models\AttributeGroup;
use CoreCommerce\Core\Database\Connection;

/**
 * Groups of attributes. They only arrange the "Specifications" table (group heading, order).
 * Errors are translation keys.
 */
class AttributeGroupService
{
    public const NAME_MIN = 2;
    public const NAME_MAX = 150;
    public const SORT_LIMIT = 100000;

    /**
     * @return array<int, array{group: AttributeGroup, attributes: int}> in display order
     */
    public function all(): array
    {
        $groups = AttributeGroup::all();
        usort($groups, fn ($a, $b) => ((int) $a->sort_order <=> (int) $b->sort_order) ?: strnatcasecmp((string) $a->name, (string) $b->name));

        $counts = [];
        $table = Connection::getQuotedTableName('attributes');
        $rows = Connection::getInstance()
            ->query("SELECT group_id, COUNT(*) FROM {$table} WHERE group_id IS NOT NULL GROUP BY group_id")
            ->fetchAll(\PDO::FETCH_NUM);

        foreach ($rows as [$groupId, $count]) {
            $counts[(int) $groupId] = (int) $count;
        }

        return array_map(fn (AttributeGroup $g) => ['group' => $g, 'attributes' => $counts[(int) $g->id] ?? 0], $groups);
    }

    /** @return ?string translation key of what is wrong with a group name (null = fine). Uniqueness is not checked. */
    public function nameError(string $name): ?string
    {
        if ($name === '' || !mb_check_encoding($name, 'UTF-8')) {
            return 'error_group_name_required';
        }

        if (preg_match('/[\p{C}]/u', $name)) {
            return 'error_group_name_invalid';
        }

        return mb_strlen($name) < self::NAME_MIN || mb_strlen($name) > self::NAME_MAX ? 'error_group_name_length' : null;
    }

    /** The group with this name; it is created when it does not exist yet. */
    public function findOrCreate(string $name): AttributeGroup
    {
        $group = AttributeGroup::where('name', '=', $name)->first();

        if ($group !== null) {
            return $group;
        }

        $group = new AttributeGroup();
        $group->name = $name;
        $group->sort_order = 0;
        $group->save();

        return $group;
    }

    /**
     * @return array{error: ?string, values: array{name: string, sort_order: string}}
     */
    public function save(array $input, ?AttributeGroup $existing = null): array
    {
        $name = is_string($input['name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $input['name']) ?? '') : '';
        $sortRaw = is_string($input['sort_order'] ?? null) ? trim($input['sort_order']) : '';
        $values = ['name' => $name, 'sort_order' => $sortRaw];

        if ($name === '' || !mb_check_encoding($name, 'UTF-8')) {
            return ['error' => 'error_group_name_required', 'values' => $values];
        }

        if (preg_match('/[\p{C}]/u', $name)) {
            return ['error' => 'error_group_name_invalid', 'values' => $values];
        }

        if (mb_strlen($name) < self::NAME_MIN || mb_strlen($name) > self::NAME_MAX) {
            return ['error' => 'error_group_name_length', 'values' => $values];
        }

        if ($sortRaw === '') {
            $sort = 0;
        } elseif (preg_match('/^-?\d{1,6}$/', $sortRaw) && abs((int) $sortRaw) <= self::SORT_LIMIT) {
            $sort = (int) $sortRaw;
        } else {
            return ['error' => 'error_sort_invalid', 'values' => $values];
        }

        $query = AttributeGroup::where('name', '=', $name);

        if ($existing !== null) {
            $query->where('id', '<>', (int) $existing->id);
        }

        if ($query->count() > 0) {
            return ['error' => 'error_group_name_taken', 'values' => $values];
        }

        $group = $existing ?? new AttributeGroup();
        $group->name = $name;
        $group->sort_order = $sort;

        try {
            $group->save();
        } catch (\RuntimeException $e) {
            $previous = $e->getPrevious();

            if ($previous instanceof \PDOException && (int) ($previous->errorInfo[1] ?? 0) === 1062) {
                return ['error' => 'error_group_name_taken', 'values' => $values];
            }

            throw $e;
        }

        return ['error' => null, 'values' => $values];
    }

    /** Attributes of a deleted group become "without group" (the database sets group_id to NULL). */
    public function delete(AttributeGroup $group): void
    {
        $group->delete();
    }
}
