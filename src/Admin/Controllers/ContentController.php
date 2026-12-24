<?php

namespace App\Admin\Controllers;

use App\Models\ContentPage;
use App\Services\ContentPageService;
use App\Services\ImageUploader;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

final class ContentController extends BaseController
{
    public function index(): void
    {
        $this->view('admin/content/index', [
            'user' => Auth::user(),
            'groups' => $this->pages()->groups(),
        ]);
    }

    public function create(): void
    {
        $this->form(null, $this->emptyValues());
    }

    public function store(): void
    {
        $result = $this->pages()->save($this->request()->post->all());

        if ($result['page'] === null) {
            http_response_code(422);
            $this->form(null, $result['values'], $result['errors']);

            return;
        }

        Flash::add('success', 'flash_content_page_created');
        $this->redirect('/admin/content');
    }

    public function edit(string $id): void
    {
        $page = $this->findOrFail($id);
        $this->form($page, $this->valuesOf($page));
    }

    public function update(string $id): void
    {
        $page = $this->findOrFail($id);
        $result = $this->pages()->save($this->request()->post->all(), $page);

        if ($result['page'] === null) {
            http_response_code(422);
            $this->form($page, $result['values'], $result['errors']);

            return;
        }

        Flash::add('success', 'flash_content_page_updated');
        $this->redirect('/admin/content/' . (int) $page->id . '/edit');
    }

    public function destroy(string $id): void
    {
        $this->findOrFail($id)->delete();
        Flash::add('success', 'flash_content_page_deleted');
        $this->redirect('/admin/content');
    }

    public function renameGroup(): void
    {
        $result = $this->pages()->renameGroup($this->request()->post->all());
        Flash::add($result['ok'] ? 'success' : 'error', $result['ok'] ? 'flash_content_group_renamed' : $result['error']);
        $this->redirect('/admin/content');
    }

    public function uploadImage(): void
    {
        $result = $this->make(ImageUploader::class)->store($this->request()->files->get('image'), 'content');

        if ($result['error'] !== null) {
            $this->json(['ok' => false, 'message' => $this->make('translator')->trans($result['error'])], 422);

            return;
        }

        $this->json(['ok' => true, 'url' => '/uploads/' . $result['path']]);
    }

    private function form(?ContentPage $page, array $values, array $errors = []): void
    {
        $translations = $this->make(TranslationForm::class);

        if (!isset($values['translations'])) {
            $values['translations'] = $page !== null ? $translations->stored(TranslationSchema::CONTENT_PAGE, (int) $page->id) : [];
        }

        // the editor shows this HTML as it is, so it is sanitized here as well
        foreach ($values['translations'] as $locale => $fields) {
            if (($fields['content'] ?? null) !== null) {
                $values['translations'][$locale]['content'] = $this->pages()->sanitize((string) $fields['content']);
            }
        }

        $this->view('admin/content/form', [
            'translation_languages' => $translations->languages(),
            'user' => Auth::user(),
            'page' => $page,
            'values' => $values,
            'errors' => $errors,
            'group_names' => $this->pages()->groupNames(),
            'rules' => [
                'title_max' => ContentPageService::TITLE_MAX,
                'slug_max' => ContentPageService::SLUG_MAX,
                'group_max' => ContentPageService::GROUP_MAX,
                'content_max' => ContentPageService::CONTENT_MAX,
                'meta_title_max' => ContentPageService::META_TITLE_MAX,
                'meta_description_max' => ContentPageService::META_DESCRIPTION_MAX,
                'sort_max' => ContentPageService::SORT_LIMIT,
                'image_max_mb' => ImageUploader::MAX_BYTES / 1048576,
            ],
        ]);
    }

    private function findOrFail(string $id): ContentPage
    {
        $page = ctype_digit($id) && strlen($id) <= 18 && (int) $id > 0 ? ContentPage::find((int) $id) : null;

        if ($page === null) {
            $this->notFound();
        }

        return $page;
    }

    private function valuesOf(ContentPage $page): array
    {
        return [
            'title' => (string) $page->title,
            'slug' => (string) $page->slug,
            'existing_group' => (string) $page->group_name,
            'new_group' => '',
            'content' => $this->pages()->sanitize((string) $page->content),
            'meta_title' => (string) ($page->meta_title ?? ''),
            'meta_description' => (string) ($page->meta_description ?? ''),
            'sort_order' => (string) $page->sort_order,
            'is_published' => (int) $page->is_published === 1,
        ];
    }

    private function emptyValues(): array
    {
        return [
            'title' => '', 'slug' => '', 'existing_group' => '', 'new_group' => '', 'content' => '',
            'meta_title' => '', 'meta_description' => '', 'sort_order' => '0', 'is_published' => false,
        ];
    }

    private function pages(): ContentPageService
    {
        return $this->make(ContentPageService::class);
    }
}
