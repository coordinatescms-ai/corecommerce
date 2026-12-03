<?php

namespace App\Admin\Controllers;

use App\Services\StockLocationService;
use App\Services\StockService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

class StockController extends BaseController
{
    public function index()
    {
        $this->page();
    }

    public function adjust()
    {
        $result = $this->stock()->adjust($this->request()->post->all(), Auth::id());

        if ($result['error'] !== null) {
            http_response_code(422);
            $this->page($result);

            return;
        }

        Flash::add('success', 'flash_stock_adjusted');
        $this->redirect('/admin/stock');
    }

    public function transfer()
    {
        $result = $this->stock()->transfer($this->request()->post->all(), Auth::id());

        if ($result['error'] !== null) {
            http_response_code(422);
            $this->page(null, $result);

            return;
        }

        Flash::add('success', 'flash_stock_transferred');
        $this->redirect('/admin/stock');
    }

    public function movements()
    {
        $sku = trim(mb_substr($this->request()->query->string('sku'), 0, StockService::SKU_MAX));
        $page = $this->pageNumber();

        $this->view('admin/stock/movements', [
            'user' => Auth::user(),
            'data' => $this->stock()->movements($page, StockService::PER_PAGE, $sku),
            'sku' => $sku,
        ]);
    }

    /**
     * @param array<string, mixed>|null $failure the failed quick adjustment (error key, params, field, entered values)
     * @param array<string, mixed>|null $transferFailure the failed transfer between locations
     */
    private function page(?array $failure = null, ?array $transferFailure = null): void
    {
        $search = trim(mb_substr($this->request()->query->string('q'), 0, 100));

        $this->view('admin/stock/index', [
            'user' => Auth::user(),
            'levels' => $this->stock()->levels($search, $this->pageNumber()),
            'recent' => $this->stock()->movements(1, 10)['rows'],
            'search' => $search,
            'failure' => $failure,
            'transfer_failure' => $transferFailure,
            'locations' => $this->make(StockLocationService::class)->all(),
            'locations_enabled' => $this->stock()->locationsEnabled(),
            'can_transfer' => $this->stock()->canTransfer(),
            'comment_max' => StockService::COMMENT_MAX,
            'sku_max' => StockService::SKU_MAX,
        ]);
    }

    private function pageNumber(): int
    {
        $page = $this->request()->query->get('page', '1');

        return is_string($page) && ctype_digit($page) && strlen($page) <= 6 ? max(1, (int) $page) : 1;
    }

    private function stock(): StockService
    {
        return $this->make(StockService::class);
    }
}
