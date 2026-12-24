<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ContentPage;
use App\Support\Slugger;
use App\Translation\ContentLocale;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\ColumnValidator;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/** Validates and stores CMS pages; validation errors are translation keys. */
final class ContentPageService
{
    public const TITLE_MAX = 150;
    public const SLUG_MAX = 150;
    public const GROUP_MAX = 100;
    public const CONTENT_MAX = 100000;
    public const META_TITLE_MAX = 255;
    public const META_DESCRIPTION_MAX = 500;
    public const SORT_LIMIT = 100000;

    public function __construct(
        private RichContentSanitizer $sanitizer,
        private ?TranslationForm $translations = null,
        private ?ContentLocale $content = null
    ) {
    }

    /** @return array<int,array{name:string,pages:array}> */
    public function groups(bool $publishedOnly = false): array
    {
        $columns = ['id', 'title', 'slug', 'group_name', 'sort_order', 'is_published'];
        $select = implode(', ', array_map(
            static fn (string $column): string => ColumnValidator::assertColumn(ContentPage::getTable(), $column),
            $columns
        ));
        $table = Connection::getQuotedTableName(ContentPage::getTable());
        $sql = "SELECT {$select} FROM {$table}";

        if ($publishedOnly) {
            $sql .= ' WHERE ' . ColumnValidator::assertColumn(ContentPage::getTable(), 'is_published') . ' = ?';
        }

        $statement = Connection::getInstance()->prepare($sql);
        $statement->execute($publishedOnly ? [1] : []);
        $pages = array_map([ContentPage::class, 'hydrate'], $statement->fetchAll(\PDO::FETCH_ASSOC));

        usort(
            $pages,
            static fn (ContentPage $a, ContentPage $b): int =>
            strnatcasecmp((string) $a->group_name, (string) $b->group_name)
            ?: ((int) $a->sort_order <=> (int) $b->sort_order)
            ?: strnatcasecmp((string) $a->title, (string) $b->title)
            ?: ((int) $a->id <=> (int) $b->id)
        );

        $groups = [];

        foreach ($pages as $page) {
            $key = mb_strtolower((string) $page->group_name, 'UTF-8');
            $groups[$key] ??= ['name' => (string) $page->group_name, 'pages' => []];
            $groups[$key]['pages'][] = $page;
        }

        return $this->localized(array_values($groups));
    }

    /**
     * The menu titles in the visitor's language. The order and the grouping stay those of the main language; a group is
     * shown under the first translated group name found among its pages.
     *
     * @param array<int,array{name:string,pages:array}> $groups
     * @return array<int,array{name:string,pages:array}>
     */
    private function localized(array $groups): array
    {
        $locale = $this->content?->locale();

        if ($locale === null || $groups === []) {
            return $groups;
        }

        $table = Connection::getQuotedTableName('content_page_translations');
        // only the two short texts: the menu is built on every page, the page texts are not needed for it
        $statement = Connection::getInstance()->prepare("SELECT page_id, title, group_name FROM {$table} WHERE locale = ?");
        $statement->execute([$locale]);
        $texts = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $texts[(int) $row['page_id']] = $row;
        }

        foreach ($groups as $i => $group) {
            $name = null;

            foreach ($group['pages'] as $page) {
                $row = $texts[(int) $page->id] ?? null;

                if ($row === null) {
                    continue;
                }

                if ((string) $row['title'] !== '') {
                    $page->title = $row['title'];
                }

                if ($name === null && (string) $row['group_name'] !== '') {
                    $name = (string) $row['group_name'];
                }
            }

            $groups[$i]['name'] = $name ?? $group['name'];
        }

        return $groups;
    }

    /** @return string[] distinct group names for the admin selector */
    public function groupNames(): array
    {
        $column = ColumnValidator::assertColumn(ContentPage::getTable(), 'group_name');
        $table = Connection::getQuotedTableName(ContentPage::getTable());
        $rows = Connection::getInstance()->query("SELECT DISTINCT {$column} FROM {$table} ORDER BY {$column}")->fetchAll(\PDO::FETCH_COLUMN);

        return array_values(array_filter($rows, static fn (mixed $name): bool => is_string($name) && $name !== ''));
    }

    /** @return array{ok:bool,error:?string} */
    public function renameGroup(array $input): array
    {
        $old = $this->groupText($input['old_name'] ?? null);
        $new = $this->groupText($input['new_name'] ?? null);

        if ($old === '' || $new === '' || mb_strlen($new, 'UTF-8') > self::GROUP_MAX || preg_match('/[\p{C}]/u', $new)) {
            return ['ok' => false, 'error' => 'error_content_group_name'];
        }

        if (!$this->groupExists($old)) {
            return ['ok' => false, 'error' => 'error_content_group_not_found'];
        }

        if (mb_strtolower($old, 'UTF-8') !== mb_strtolower($new, 'UTF-8') && $this->groupExists($new)) {
            return ['ok' => false, 'error' => 'error_content_group_exists'];
        }

        TransactionManager::transaction(static fn () => ContentPage::where('group_name', '=', $old)->update(['group_name' => $new]));

        return ['ok' => true, 'error' => null];
    }

    /** @return array{page:?ContentPage,errors:array<string,string>,values:array<string,mixed>} */
    public function save(array $input, ?ContentPage $existing = null): array
    {
        $values = $this->normalize($input);
        $errors = [];

        $this->validateText($values['title'], 1, self::TITLE_MAX, 'error_content_title', 'error_content_title_length', 'title', $errors);
        $this->validateText($values['group_name'], 1, self::GROUP_MAX, 'error_content_group', 'error_content_group_length', 'group_name', $errors);

        if ($values['new_group'] === '' && $values['existing_group'] !== '' && !$this->groupExists($values['existing_group'])) {
            $errors['group_name'] = 'error_content_group_choice';
        }

        if ($values['slug'] === '') {
            $values['slug'] = Slugger::slug($values['title'], self::SLUG_MAX);
        }

        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $values['slug']) || strlen($values['slug']) > self::SLUG_MAX) {
            $errors['slug'] = 'error_content_slug';
        }

        if ($values['slug'] !== '' && $this->slugExists($values['slug'], $existing !== null ? (int) $existing->id : null)) {
            $errors['slug'] = 'error_content_slug_taken';
        }

        if (!empty($values['_content_too_large']) || mb_strlen($values['content'], 'UTF-8') > self::CONTENT_MAX) {
            $errors['content'] = 'error_content_body_length';
        } elseif (trim(strip_tags($values['content'])) === '' && !str_contains($values['content'], '<img ')) {
            $errors['content'] = 'error_content_body';
        }

        $this->validateText($values['meta_title'], 0, self::META_TITLE_MAX, '', 'error_content_meta_title_length', 'meta_title', $errors);
        $this->validateText($values['meta_description'], 0, self::META_DESCRIPTION_MAX, '', 'error_content_meta_description_length', 'meta_description', $errors);

        if (!preg_match('/^\d{1,6}$/', $values['sort_order']) || (int) $values['sort_order'] > self::SORT_LIMIT) {
            $errors['sort_order'] = 'error_sort_invalid';
        }

        $translations = $this->translations?->clean(TranslationSchema::CONTENT_PAGE, $input['translations'] ?? null) ?? ['rows' => [], 'errors' => []];
        $values['translations'] = $translations['rows'];

        if ($translations['errors'] !== []) {
            $errors['translations'] = $translations['errors'];
        }

        if ($errors !== []) {
            return ['page' => null, 'errors' => $errors, 'values' => $values];
        }

        $page = $existing ?? new ContentPage();
        $page->title = $values['title'];
        $page->slug = $values['slug'];
        $page->group_name = $values['group_name'];
        $page->content = $values['content'];
        $page->meta_title = $values['meta_title'] !== '' ? $values['meta_title'] : null;
        $page->meta_description = $values['meta_description'] !== '' ? $values['meta_description'] : null;
        $page->sort_order = (int) $values['sort_order'];
        $page->is_published = $values['is_published'] ? 1 : 0;

        try {
            TransactionManager::transaction(function () use ($page, $translations): void {
                $page->save();

                if ($translations['rows'] !== []) {
                    $this->translations?->save(TranslationSchema::CONTENT_PAGE, (int) $page->id, $translations['rows']);
                }
            });
        } catch (\RuntimeException $e) {
            $previous = $e->getPrevious();

            if ($previous instanceof \PDOException && (int) ($previous->errorInfo[1] ?? 0) === 1062) {
                return ['page' => null, 'errors' => ['slug' => 'error_content_slug_taken'], 'values' => $values];
            }

            throw $e;
        }

        return ['page' => $page, 'errors' => [], 'values' => $values];
    }

    public function sanitize(string $content): string
    {
        return $this->sanitizer->sanitize($content);
    }

    private function normalize(array $input): array
    {
        $text = static fn (string $key): string => is_string($input[$key] ?? null) && mb_check_encoding($input[$key], 'UTF-8')
            ? trim(str_replace("\0", '', $input[$key]))
            : '';
        $content = $text('content');
        $contentTooLarge = mb_strlen($content, 'UTF-8') > self::CONTENT_MAX * 3;

        return [
            'title' => trim(preg_replace('/\s+/u', ' ', $text('title')) ?? ''),
            'slug' => strtolower($text('slug')),
            'existing_group' => trim(preg_replace('/\s+/u', ' ', $text('existing_group')) ?? ''),
            'new_group' => trim(preg_replace('/\s+/u', ' ', $text('new_group')) ?? ''),
            'group_name' => trim(preg_replace('/\s+/u', ' ', $text('new_group') !== '' ? $text('new_group') : $text('existing_group')) ?? ''),
            'content' => $contentTooLarge ? '' : $this->sanitizer->sanitize($content),
            '_content_too_large' => $contentTooLarge,
            'meta_title' => trim(preg_replace('/\s+/u', ' ', $text('meta_title')) ?? ''),
            'meta_description' => trim(preg_replace('/\s+/u', ' ', $text('meta_description')) ?? ''),
            'sort_order' => $text('sort_order') !== '' ? $text('sort_order') : '0',
            'is_published' => ($input['is_published'] ?? '0') === '1',
        ];
    }

    private function validateText(string $value, int $min, int $max, string $emptyError, string $lengthError, string $field, array &$errors): void
    {
        if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{C}]/u', $value)) {
            $errors[$field] = $emptyError !== '' ? $emptyError : $lengthError;

            return;
        }

        $length = mb_strlen($value, 'UTF-8');

        if ($length < $min && $emptyError !== '') {
            $errors[$field] = $emptyError;
        } elseif ($length > $max) {
            $errors[$field] = $lengthError;
        }
    }

    private function slugExists(string $slug, ?int $ignoreId): bool
    {
        $query = ContentPage::where('slug', '=', $slug);

        if ($ignoreId !== null) {
            $query->where('id', '<>', $ignoreId);
        }

        return $query->count() > 0;
    }

    private function groupExists(string $name): bool
    {
        return ContentPage::where('group_name', '=', $name)->count() > 0;
    }

    private function groupText(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return '';
        }

        return trim(preg_replace('/\s+/u', ' ', str_replace("\0", '', $value)) ?? '');
    }
}
