<?php

namespace App\Admin\Controllers;

use App\Services\AppearanceLayout;
use App\Services\BlockSettingsService;
use App\Services\HomeBannerService;
use App\Services\HomeTopSettingsService;
use App\Services\ImageUploader;
use App\Services\ProductImageProcessor;
use App\Services\ProductListService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/** Settings → Appearance: which blocks every page of the storefront is built from and the settings of the blocks. */
class AppearanceController extends BaseController
{
    public function index()
    {
        $this->page($this->homeTop()->formValues());
    }

    public function saveHomeTop()
    {
        $result = $this->homeTop()->save($this->request()->post->all(), $this->request()->files->all());
        $enabled = $this->request()->post->string('enabled') === '1';

        if (!$result['saved']) {
            http_response_code(422);
            $this->page($result['values'], $result['errors'], $result['params'], ['home.top' => ['values' => ['enabled' => $enabled, 'titles' => []], 'errors' => [], 'params' => []]]);

            return;
        }

        // one form: the texts and the "show the block" checkbox
        $this->blocks()->save('home.top', ['enabled' => $enabled ? '1' : '']);

        Flash::add('success', 'flash_appearance_home_top_saved');
        $this->redirect('/admin/settings/appearance#appearance-block-home-1');
    }

    /** Shows / hides one block and sets its heading (per language). */
    public function saveBlock()
    {
        $block = $this->request()->post->string('block');
        $result = $this->blocks()->save($block, $this->request()->post->all());

        if ($result === null) {
            http_response_code(404);
            $this->redirect('/admin/settings/appearance');

            return;
        }

        if (!$result['saved']) {
            http_response_code(422);
            $this->page($this->homeTop()->formValues(), [], [], [$block => $result]);

            return;
        }

        Flash::add('success', 'flash_appearance_block_saved');
        [$page] = explode('.', $block, 2);
        $this->redirect('/admin/settings/appearance#appearance-block-' . $page . '-' . AppearanceLayout::position($block));
    }

    /** @param array<string,array> $failedBlocks block => result of a rejected save */
    private function page(array $homeValues, array $errors = [], array $errorParams = [], array $failedBlocks = []): void
    {
        $translator = $this->make('translator');
        $locales = $this->make('locale');
        $homeTop = $this->homeTop();
        $labels = [];

        foreach ($homeTop->locales() as $code) {
            $labels[$code] = $locales->getLocaleFlag($code) . ' ' . $locales->getLocaleNativeName($code);
        }

        $blockForms = $this->blocks()->formValues();

        foreach ($failedBlocks as $key => $failed) {
            $blockForms[$key]['enabled'] = $failed['values']['enabled'];
            $blockForms[$key]['titles'] = $failed['values']['titles'] + $blockForms[$key]['titles'];
            $blockForms[$key]['errors'] = $failed['errors'];
            $blockForms[$key]['params'] = $failed['params'];
        }

        $bannerService = $this->make(HomeBannerService::class);
        $now = new \DateTimeImmutable();
        $banners = [];

        foreach ($bannerService->all() as $banner) {
            $banners[] = [
                'id' => (int) $banner->id,
                'status' => $bannerService->status($banner, $now),
                'enabled' => (int) $banner->is_enabled === 1,
                'sort' => (int) $banner->sort_order,
                'link' => (string) $banner->link_url,
                'starts' => $banner->starts_at ? (string) $banner->starts_at : '',
                'ends' => $banner->ends_at ? (string) $banner->ends_at : '',
                'desktop' => ProductImageProcessor::bannerUrl((string) $banner->desktop_image),
                'mobile' => $banner->mobile_image ? ProductImageProcessor::bannerUrl((string) $banner->mobile_image) : null,
            ];
        }

        $listService = $this->make(ProductListService::class);
        $locale = (string) $translator->getLocale();
        $lists = [];

        foreach ($listService->all() as $list) {
            $ids = $listService->productIds($list);
            $lists[] = [
                'id' => (int) $list->id,
                'title' => $listService->title($list, $locale),
                'enabled' => (int) $list->is_enabled === 1,
                'sort' => (int) $list->sort_order,
                'count' => count($ids),
                'available' => count($listService->availableProducts($ids)),
            ];
        }

        $this->view('admin/settings/appearance', [
            'lists' => $lists,
            'lists_max' => ProductListService::MAX_LISTS,
            'banners' => $banners,
            'banners_max' => HomeBannerService::MAX_BANNERS,
            'banners_shown' => HomeBannerService::SHOWN_MAX,
            'block_forms' => $blockForms,
            'block_locales' => $labels,
            'block_title_max' => BlockSettingsService::TITLE_MAX,
            'user' => Auth::user(),
            'active_tab' => 'appearance',
            'pages' => AppearanceLayout::pages(fn (string $key): string => (string) $translator->trans($key)),
            'home_top' => [
                'locales' => $labels,
                'values' => $homeValues,
                'defaults' => $homeTop->defaults($translator),
                'errors' => $errors,
                'params' => $errorParams,
                'cards' => HomeTopSettingsService::CARDS,
                'max' => HomeTopSettingsService::MAX,
                'image_max_mb' => ImageUploader::MAX_BYTES / 1048576,
                'image_max_bytes' => ImageUploader::MAX_BYTES,
            ],
        ]);
    }

    private function blocks(): BlockSettingsService
    {
        return $this->make(BlockSettingsService::class);
    }

    private function homeTop(): HomeTopSettingsService
    {
        return $this->make(HomeTopSettingsService::class);
    }
}
