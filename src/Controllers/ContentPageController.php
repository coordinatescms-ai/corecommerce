<?php

namespace App\Controllers;

use App\Models\ContentPage;
use App\Services\ContentPageService;
use App\Services\SeoService;
use CoreCommerce\Controllers\BaseController;

final class ContentPageController extends BaseController
{
    public function show(string $slug): void
    {
        $page = ContentPage::where('slug', '=', $slug)->where('is_published', '=', 1)->first();

        if ($page === null) {
            $this->notFound();

            return;
        }

        $content = $this->make(ContentPageService::class)->sanitize((string) $page->content);
        $this->view('content/page', [
            'page' => $page,
            'safe_content' => $content,
            'canonical' => '/pages/' . rawurlencode((string) $page->slug),
            'seo' => $this->make(SeoService::class)->forContent(
                (string) $page->title,
                (string) $page->slug,
                $content,
                (string) ($page->meta_title ?? ''),
                (string) ($page->meta_description ?? '')
            ),
        ]);
    }
}
