<?php

declare(strict_types=1);

namespace App\Admin\Controllers;

use App\Services\StockLocationService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/** Stock locations (warehouses): the list with the form, reached from the Stock page. */
class StockLocationController extends BaseController
{
    public function index()
    {
        $this->page();
    }

    public function store()
    {
        $result = $this->locations()->save(null, $this->request()->post->all());

        if ($result['error'] !== null) {
            http_response_code(422);
            $this->page($result, null);

            return;
        }

        Flash::add('success', 'flash_location_saved');
        $this->redirect('/admin/stock/locations');
    }

    public function update($id)
    {
        $id = $this->id($id);
        $result = $this->locations()->save($id, $this->request()->post->all());

        if ($result['error'] !== null) {
            http_response_code(422);
            $this->page($result, $id);

            return;
        }

        Flash::add('success', 'flash_location_saved');
        $this->redirect('/admin/stock/locations');
    }

    public function makeDefault($id)
    {
        $error = $this->locations()->makeDefault($this->id($id));

        $error === null ? Flash::add('success', 'flash_location_default') : Flash::add('error', $error);
        $this->redirect('/admin/stock/locations');
    }

    public function destroy($id)
    {
        $error = $this->locations()->delete($this->id($id));

        $error === null ? Flash::add('success', 'flash_location_deleted') : Flash::add('error', $error);
        $this->redirect('/admin/stock/locations');
    }

    /**
     * @param array<string, mixed>|null $failure the failed form (error key, params, field, entered values)
     * @param int|null $editId the location the failed form belongs to (null = the new-location form)
     */
    private function page(?array $failure = null, ?int $editId = null): void
    {
        $this->view('admin/stock/locations', [
            'user' => Auth::user(),
            'locations' => $this->locations()->all(),
            'failure' => $failure,
            'failure_id' => $failure !== null ? $editId : null,
            'name_max' => StockLocationService::NAME_MAX,
            'address_max' => StockLocationService::ADDRESS_MAX,
            'external_max' => StockLocationService::EXTERNAL_MAX,
        ]);
    }

    private function id(mixed $id): int
    {
        return is_string($id) && ctype_digit($id) && strlen($id) <= 18 ? (int) $id : 0;
    }

    private function locations(): StockLocationService
    {
        return $this->make(StockLocationService::class);
    }
}
