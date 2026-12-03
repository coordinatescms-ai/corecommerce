<?php

namespace App\Controllers;

use App\Models\Product;
use App\Services\ProductReviewService;
use App\Support\RateLimit\RateLimiter;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Security\Auth;

final class ProductReviewController extends BaseController
{
    public function page(string $id): void
    {
        $product = $this->product($id);
        $offset = max(0, $this->request()->query->toInt('offset'));
        $this->json(['rows' => $this->make(ProductReviewService::class)->page((int) $product->id, $offset), 'total' => $this->make(ProductReviewService::class)->summary((int) $product->id)['total']]);
    }

    public function store(string $id): void
    {
        $product = $this->product($id);
        $user = Auth::user();
        $limiter = $this->make(RateLimiter::class);
        $visitor = \App\Security\ClientIp::current();
        if (!$limiter->hit('reviews:add', $visitor, 6, 600) || !$limiter->hit('reviews:day', $visitor, 30, 86400)) {
            header('Retry-After: 600');
            $this->json(['ok' => false, 'error' => $this->make('translator')->trans('reviews_error_too_many')], 429);
            return;
        }
        $rating = ctype_digit((string) $this->request()->post->get('rating', '')) ? (int) $this->request()->post->get('rating') : null;
        $parent = ctype_digit((string) $this->request()->post->get('parent_id', '')) ? (int) $this->request()->post->get('parent_id') : null;
        $name = $user ? (string) ($user['name'] ?? '') : $this->request()->post->string('name');
        $result = $this->make(ProductReviewService::class)->add((int) $product->id, $parent, $name, $this->request()->post->string('body'), $rating, $user ? (int) $user['id'] : null);
        if (!$result['ok']) {
            $this->json(['ok' => false, 'errors' => $result['errors']], 422);
            return;
        }
        $service = $this->make(ProductReviewService::class);
        $this->json(['ok' => true, 'review' => $service->findVisible($result['id']), 'summary' => $service->summary((int) $product->id)]);
    }

    private function product(string $id): Product
    {
        $product = ctype_digit($id) ? Product::find((int) $id) : null;
        if (!$product) {
            $this->notFound();
        }
        return $product;
    }
}
