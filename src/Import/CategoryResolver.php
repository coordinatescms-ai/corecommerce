<?php

declare(strict_types=1);

namespace App\Import;

use App\Models\Category;

/**
 * Finds a category from the text of a CSV cell: its id (digits), its name, or a path "Parent > Child > Grandchild".
 * A name that belongs to several categories is refused as ambiguous: the cell must then hold the id or the full path.
 */
final class CategoryResolver
{
    /** @var array<int, array{id: int, name: string, parent: ?int}>|null */
    private ?array $all = null;

    /**
     * @return array{id: ?int, error: ?string} error = a translation key
     */
    public function resolve(string $value): array
    {
        $value = trim($value);

        if ($value === '') {
            return ['id' => null, 'error' => null];
        }

        $all = $this->load();

        if (preg_match('/^\d{1,18}$/', $value) && isset($all[(int) $value])) {
            return ['id' => (int) $value, 'error' => null];
        }

        $parts = array_values(array_filter(array_map([self::class, 'key'], explode('>', $value)), static fn (string $p): bool => $p !== ''));

        if ($parts === []) {
            return ['id' => null, 'error' => 'import_error_category_not_found'];
        }

        // the first part may be any category of that name, the next ones must be its children
        $candidates = array_keys(array_filter($all, fn (array $c): bool => self::key($c['name']) === $parts[0]));

        if (count($parts) > 1) {
            // a path starts at the top of the tree
            $candidates = array_values(array_filter($candidates, fn (int $id): bool => $all[$id]['parent'] === null));
        }

        foreach (array_slice($parts, 1) as $part) {
            $next = [];

            foreach ($candidates as $id) {
                foreach ($all as $child) {
                    if ($child['parent'] === $id && self::key($child['name']) === $part) {
                        $next[] = $child['id'];
                    }
                }
            }

            $candidates = $next;
        }

        if ($candidates === []) {
            return ['id' => null, 'error' => 'import_error_category_not_found'];
        }

        if (count($candidates) > 1) {
            return ['id' => null, 'error' => 'import_error_category_ambiguous'];
        }

        return ['id' => $candidates[0], 'error' => null];
    }

    /** Names are compared without case and without repeated spaces. */
    private static function key(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name), 'UTF-8');
    }

    /** @return array<int, array{id: int, name: string, parent: ?int}> */
    private function load(): array
    {
        if ($this->all === null) {
            $this->all = [];

            foreach (Category::all() as $category) {
                $id = (int) $category->id;
                $this->all[$id] = ['id' => $id, 'name' => (string) $category->name, 'parent' => $category->parent_id !== null ? (int) $category->parent_id : null];
            }
        }

        return $this->all;
    }
}
