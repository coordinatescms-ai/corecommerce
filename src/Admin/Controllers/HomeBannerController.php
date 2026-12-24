<?php

namespace App\Admin\Controllers;

use App\Models\HomeBanner;
use App\Services\AppearanceLayout;
use App\Services\HomeBannerService;
use App\Services\ProductImageProcessor;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/** Settings → Appearance → Home page → Banner rotator: create, edit, enable, order and delete banners. */
class HomeBannerController extends BaseController
{
    private function backUrl(): string
    {
        return '/admin/settings/appearance#appearance-block-home-' . AppearanceLayout::position('home.banners');
    }

    public function create()
    {
        $this->form(null, $this->banners()->blankValues());
    }

    public function store()
    {
        $result = $this->banners()->save($this->request()->post->all(), $this->request()->files->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->form(null, $result['values'], $result['errors'], $result['params']);

            return;
        }

        $this->done('flash_banner_created', $result['warnings']);
    }

    public function edit($id)
    {
        $banner = $this->findOrFail($id);
        $this->form($banner, $this->banners()->valuesOf($banner));
    }

    public function update($id)
    {
        $banner = $this->findOrFail($id);
        $result = $this->banners()->save($this->request()->post->all(), $this->request()->files->all(), $banner);

        if (!$result['saved']) {
            http_response_code(422);
            $this->form($banner, $result['values'], $result['errors'], $result['params']);

            return;
        }

        $this->done('flash_banner_updated', $result['warnings']);
    }

    public function toggle($id)
    {
        $this->banners()->toggle($this->findOrFail($id));
        Flash::add('success', 'flash_banner_toggled');
        $this->redirect($this->backUrl());
    }

    public function destroy($id)
    {
        $this->banners()->delete($this->findOrFail($id));
        Flash::add('success', 'flash_banner_deleted');
        $this->redirect($this->backUrl());
    }

    public function order()
    {
        if ($this->banners()->reorder($this->request()->post->get('order'))) {
            Flash::add('success', 'flash_banner_order_saved');
        } else {
            Flash::add('error', 'error_banner_order_invalid_list');
        }

        $this->redirect($this->backUrl());
    }

    private function done(string $flash, array $warnings): void
    {
        Flash::add('success', $flash);

        foreach ($warnings as $warning) {
            Flash::add('warning', $warning);
        }

        $this->redirect($this->backUrl());
    }

    private function form(?HomeBanner $banner, array $values, array $errors = [], array $params = []): void
    {
        $translator = $this->make('translator');
        $locales = $this->make('locale');
        $labels = [];

        foreach ($this->make(\App\Services\LocalizationSettingsService::class)->formValues()['locales'] as $code) {
            $labels[$code] = $locales->getLocaleFlag($code) . ' ' . $locales->getLocaleNativeName($code);
        }

        $this->view('admin/settings/banner_form', [
            'user' => Auth::user(),
            'active_tab' => 'appearance',
            'back_url' => $this->backUrl(),
            'banner' => $banner,
            'values' => $values,
            'errors' => $errors,
            'params' => $params,
            'locales' => $labels,
            'picture_languages' => $this->banners()->pictureLanguages(),
            'language_pictures' => $this->languagePictures($banner),
            'sizes' => HomeBannerService::SIZES,
            'alt_max' => HomeBannerService::ALT_MAX,
            'link_max' => HomeBannerService::LINK_MAX,
            'file_max_mb' => ProductImageProcessor::MAX_BYTES / 1048576,
            'file_max_bytes' => ProductImageProcessor::MAX_BYTES,
            'desktop_url' => $banner ? ProductImageProcessor::bannerUrl((string) $banner->desktop_image) : null,
            'mobile_url' => $banner && $banner->mobile_image ? ProductImageProcessor::bannerUrl((string) $banner->mobile_image) : null,
        ]);
    }

    /** @return array<string, array{desktop: ?string, mobile: ?string}> language => URLs of its own pictures */
    private function languagePictures(?HomeBanner $banner): array
    {
        $result = [];

        foreach ($banner !== null ? $this->banners()->pictures((int) $banner->id) : [] as $code => $pictures) {
            $result[$code] = array_map(static fn (?string $name): ?string => $name !== null ? ProductImageProcessor::bannerUrl($name) : null, $pictures);
        }

        return $result;
    }

    private function findOrFail(mixed $id): HomeBanner
    {
        $id = (string) $id;
        $banner = ctype_digit($id) && strlen($id) <= 9 && (int) $id > 0 ? $this->banners()->find((int) $id) : null;

        if ($banner === null) {
            $this->notFound();
        }

        return $banner;
    }

    private function banners(): HomeBannerService
    {
        return $this->make(HomeBannerService::class);
    }
}
