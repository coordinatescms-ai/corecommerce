<?php

namespace App\Admin\Controllers;

use App\Admin\LineChart;
use App\Services\AdminDashboardService;
use App\Services\CacheClearService;
use App\Services\SystemSummaryService;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Security\Auth;

class DashboardController extends BaseController
{
    public function index()
    {
        $service = $this->make(AdminDashboardService::class);
        $days = $service->dailySales(7);

        $this->view('admin/dashboard', [
            'user' => Auth::user(),
            'totals' => $service->totals(),
            'days' => $days,
            'chart' => LineChart::build(array_column($days, 'total')),
            'orders' => $service->recentOrders(),
            'system' => $this->make(SystemSummaryService::class)->summary(),
        ]);
    }

    /** The button at the bottom of the home page. */
    public function clearCache()
    {
        $result = $this->make(CacheClearService::class)->clear();

        Flash::add($result['app'] ? 'success' : 'error', $result['app'] ? 'flash_cache_cleared' : 'error_cache_clear_failed');
        $this->redirect('/admin');
    }
}
