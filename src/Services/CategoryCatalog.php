<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Category;
use App\Translation\CatalogTranslator;
use App\Translation\TranslationSchema;

/**
 * Public (storefront) view of the category tree.
 *
 * The URL of a category is built from the slugs of all its ancestors:
 * /categories/{root}/{child}/{grandchild}. The data is loaded once and reused for the whole request.
 * Broken data (a missing parent, a cycle) never causes a loop: the chain simply ends there.
 */
class CategoryCatalog
{
    public const BASE_URL = '/categories';
    private const MAX_DEPTH = 20;

    /** @var array<int,Category>|null */
    private ?array $byId = null;
    /** @var array<int,int[]> parent id => child ids (name order) */
    private array $childrenOf = [];
    /** @var int[] */
    private array $rootIds = [];

    public function __construct(private CatalogTranslator $translator)
    {
    }

    /**
     * @return Category[] ordered by name
     */
    public function roots(): array
    {
        $this->load();

        return array_map(fn (int $id) => $this->byId[$id], $this->rootIds);
    }

    /**
     * @return Category[] ordered by name
     */
    public function children(int $id): array
    {
        $this->load();

        return array_map(fn (int $childId) => $this->byId[$childId], $this->childrenOf[$id] ?? []);
    }

    public function find(int $id): ?Category
    {
        $this->load();

        return $this->byId[$id] ?? null;
    }

    /**
     * Ancestors from the root down to (and including) the category.
     *
     * @return Category[]
     */
    public function chain(Category $category): array
    {
        $this->load();

        $chain = [$category];
        $seen = [(int) $category->id => true];
        $parentId = $category->parent_id !== null ? (int) $category->parent_id : null;

        while ($parentId !== null && count($chain) < self::MAX_DEPTH) {
            $parent = $this->byId[$parentId] ?? null;

            if ($parent === null || isset($seen[$parentId])) {
                break;
            }

            $seen[$parentId] = true;
            array_unshift($chain, $parent);
            $parentId = $parent->parent_id !== null ? (int) $parent->parent_id : null;
        }

        return $chain;
    }

    public function url(Category $category): string
    {
        return self::BASE_URL . '/' . implode('/', array_map(
            fn (Category $c) => rawurlencode((string) $c->slug),
            $this->chain($category)
        ));
    }

    /**
     * Finds the category for the slugs of a URL path (the last slug identifies it).
     * Returns null for an empty or oversized path.
     *
     * @param string[] $slugs
     */
    public function resolve(array $slugs): ?Category
    {
        $this->load();

        if ($slugs === [] || count($slugs) > self::MAX_DEPTH) {
            return null;
        }

        $last = strtolower((string) end($slugs));

        foreach ($this->byId as $category) {
            if (strtolower((string) $category->slug) === $last) {
                return $category;
            }
        }

        return null;
    }

    /**
     * Ids of the category and all of its descendants (cycle-safe).
     *
     * @return int[]
     */
    public function descendantIds(int $rootId): array
    {
        $this->load();

        $ids = [$rootId => true];
        $queue = [$rootId];

        while ($queue !== []) {
            $current = array_shift($queue);

            foreach ($this->childrenOf[$current] ?? [] as $childId) {
                if (!isset($ids[$childId])) {
                    $ids[$childId] = true;
                    $queue[] = $childId;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * Tree for the sidebar. A branch is "open" when it contains the active category.
     *
     * @return array<int,array{category: Category, url: string, active: bool, open: bool, children: array}>
     */
    public function sidebar(?Category $active): array
    {
        $this->load();

        $activeChain = [];

        if ($active !== null) {
            foreach ($this->chain($active) as $category) {
                $activeChain[(int) $category->id] = true;
            }
        }

        $activeId = $active !== null ? (int) $active->id : null;

        $build = function (int $id, string $prefix, int $depth) use (&$build, $activeChain, $activeId): array {
            $category = $this->byId[$id];
            $url = $prefix . '/' . rawurlencode((string) $category->slug);
            $children = [];

            if ($depth < self::MAX_DEPTH) {
                foreach ($this->childrenOf[$id] ?? [] as $childId) {
                    $children[] = $build($childId, $url, $depth + 1);
                }
            }

            return [
                'category' => $category,
                'url' => $url,
                'active' => $id === $activeId,
                'open' => isset($activeChain[$id]),
                'children' => $children,
            ];
        };

        return array_map(fn (int $id) => $build($id, self::BASE_URL, 1), $this->rootIds);
    }

    /**
     * Breadcrumb items [{name, url}] for the ancestors of a category (the category itself is not included).
     *
     * @return array<int,array{name: string, url: string}>
     */
    public function ancestors(Category $category): array
    {
        $items = [];
        $prefix = self::BASE_URL;
        $chain = $this->chain($category);
        array_pop($chain);

        foreach ($chain as $ancestor) {
            $prefix .= '/' . rawurlencode((string) $ancestor->slug);
            $items[] = ['name' => (string) $ancestor->name, 'url' => $prefix];
        }

        return $items;
    }

    private function load(): void
    {
        if ($this->byId !== null) {
            return;
        }

        // names and texts in the language of the visitor; the order of the tree follows the shown names
        $all = $this->translator->models(TranslationSchema::CATEGORY, Category::all());
        usort($all, fn ($a, $b) => strnatcasecmp((string) $a->name, (string) $b->name) ?: ((int) $a->id <=> (int) $b->id));

        $this->byId = [];

        foreach ($all as $category) {
            $this->byId[(int) $category->id] = $category;
        }

        foreach ($this->byId as $id => $category) {
            $parentId = $category->parent_id !== null ? (int) $category->parent_id : null;

            if ($parentId === null) {
                $this->rootIds[] = $id;
            } elseif (isset($this->byId[$parentId]) && $parentId !== $id) {
                $this->childrenOf[$parentId][] = $id;
            }
            // A category whose parent is missing (or itself) is not reachable from the roots; its own URL still works.
        }
    }
}
