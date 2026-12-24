<?php

declare(strict_types=1);

namespace App\Admin\Controllers;

use App\Models\AttributeGroup;
use App\Services\AttributeGroupService;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

class AttributeGroupController extends BaseController
{
    public function index()
    {
        $this->page();
    }

    public function store()
    {
        $result = $this->groups()->save($this->request()->post->all());

        if ($result['error'] !== null) {
            http_response_code(422);
            $this->page(['target' => 'new', 'message' => $result['error'], 'values' => $result['values'], 'translation_errors' => $result['translation_errors']]);

            return;
        }

        Flash::add('success', 'flash_group_created');
        $this->redirect('/admin/attributes/groups');
    }

    public function update($id)
    {
        $group = $this->findOrFail($id);
        $result = $this->groups()->save($this->request()->post->all(), $group);

        if ($result['error'] !== null) {
            http_response_code(422);
            $this->page(['target' => (string) (int) $group->id, 'message' => $result['error'], 'values' => $result['values'], 'translation_errors' => $result['translation_errors']]);

            return;
        }

        Flash::add('success', 'flash_group_updated');
        $this->redirect('/admin/attributes/groups');
    }

    public function destroy($id)
    {
        $this->groups()->delete($this->findOrFail($id));

        Flash::add('success', 'flash_group_deleted');
        $this->redirect('/admin/attributes/groups');
    }

    /** @param array{target: string, message: string, values: array, translation_errors: array}|null $failure the form that failed (shown with its input) */
    private function page(?array $failure = null): void
    {
        $rows = $this->groups()->all();
        $translations = $this->make(TranslationForm::class);

        $this->view('admin/attributes/groups', [
            'user' => Auth::user(),
            'rows' => $rows,
            'translation_languages' => $translations->languages(),
            'translations' => $translations->storedMany(TranslationSchema::ATTRIBUTE_GROUP, array_map(static fn (array $row): int => (int) $row['group']->id, $rows)),
            'failure' => $failure,
            'rules' => [
                'name_min' => AttributeGroupService::NAME_MIN,
                'name_max' => AttributeGroupService::NAME_MAX,
            ],
        ]);
    }

    private function findOrFail(mixed $id): AttributeGroup
    {
        $id = (string) $id;
        $group = ctype_digit($id) && strlen($id) <= 18 && (int) $id > 0 ? AttributeGroup::find((int) $id) : null;

        if ($group === null) {
            $this->notFound();
        }

        return $group;
    }

    private function groups(): AttributeGroupService
    {
        return $this->make(AttributeGroupService::class);
    }
}
