<?php

namespace App\Admin\Controllers;

use App\Services\ProductReviewService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

final class ReviewsController extends BaseController
{
    public function index(): void
    {
        $q = mb_substr(trim($this->request()->query->string('q')), 0, 100);
        $requestedStatus = $this->request()->query->string('status');
        $status = $requestedStatus === 'visible' ? 'visible' : (in_array($requestedStatus, ['hidden', 'blocked'], true) ? 'hidden' : '');
        $rows = $this->make(ProductReviewService::class)->adminList($q, $status);
        foreach ($rows as &$row) {
            $row['created_at'] = new \DateTimeImmutable((string) $row['created_at']);
        }
        unset($row);
        $this->view('admin/reviews/index', ['user' => Auth::user(), 'rows' => $rows, 'q' => $q, 'status' => $status]);
    }

    public function visibility(string $id): void
    {
        if (ctype_digit($id)) {
            $this->make(ProductReviewService::class)->setVisible((int) $id, $this->request()->post->string('visible') === '1');
        }
        $this->redirect('/admin/reviews');
    }

    public function bulk(): void
    {
        $rawIds = $this->request()->post->array('ids');
        $ids = array_values(array_unique(array_filter(array_map(static function ($id): int {
            return is_scalar($id) && ctype_digit((string) $id) ? (int) $id : 0;
        }, $rawIds))));
        $action = $this->request()->post->string('action');
        $this->make(ProductReviewService::class)->bulk($ids, $action);
        $this->redirect('/admin/reviews');
    }

    public function destroy(string $id): void
    {
        if (ctype_digit($id)) {
            $this->make(ProductReviewService::class)->delete((int) $id);
        }
        $this->redirect('/admin/reviews');
    }
}
