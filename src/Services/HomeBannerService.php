<?php

namespace App\Services;

use App\Models\HomeBanner;

/**
 * Banners of the home page rotator: validation, saving, order, and the list shown to visitors.
 * Pictures are processed by ProductImageProcessor (the same WebP settings as product photos).
 * Errors are translation keys, per field; warnings never block the saving.
 */
class HomeBannerService
{
    public const MAX_BANNERS = 20;
    public const SHOWN_MAX = 10;
    public const ALT_MAX = 160;
    public const LINK_MAX = 500;
    public const ORDER_MAX = 9999;

    /** kind => [max width, max height, min width, min height, recommended width, recommended height, ratio range for the warning] */
    public const SIZES = [
        'desktop' => ['max_w' => 1920, 'max_h' => 1080, 'min_w' => 1200, 'min_h' => 300, 'rec_w' => 1920, 'rec_h' => 600, 'ratio' => [2.4, 4.0]],
        'mobile' => ['max_w' => 1080, 'max_h' => 1440, 'min_w' => 600, 'min_h' => 600, 'rec_w' => 1080, 'rec_h' => 1080, 'ratio' => [0.8, 1.25]],
    ];

    public function __construct(private ProductImageProcessor $images, private LocalizationSettingsService $localization)
    {
    }

    /** @return HomeBanner[] in the display order */
    public function all(): array
    {
        $rows = HomeBanner::all();
        usort($rows, fn ($a, $b) => [(int) $a->sort_order, (int) $a->id] <=> [(int) $b->sort_order, (int) $b->id]);

        return $rows;
    }

    public function find(int $id): ?HomeBanner
    {
        return $id > 0 ? HomeBanner::find($id) : null;
    }

    /** disabled | scheduled (starts later) | expired | active */
    public function status(HomeBanner $banner, ?\DateTimeImmutable $now = null): string
    {
        $now ??= new \DateTimeImmutable();
        $stamp = $now->format('Y-m-d H:i:s');

        if ((int) $banner->is_enabled !== 1) {
            return 'disabled';
        }

        if ($banner->starts_at !== null && (string) $banner->starts_at > $stamp) {
            return 'scheduled';
        }

        if ($banner->ends_at !== null && (string) $banner->ends_at < $stamp) {
            return 'expired';
        }

        return 'active';
    }

    /**
     * Banners for the home page: enabled, inside their period, in the display order.
     *
     * @return array<int,array{desktop: string, mobile: ?string, link: string, alt: string}>
     */
    public function active(string $locale, ?\DateTimeImmutable $now = null): array
    {
        $out = [];

        try {
            $banners = $this->all();
        } catch (\PDOException $e) {
            // the migration 2026_11_15_000001_home_banners is not run yet: the home page must still open
            error_log('HomeBannerService: ' . $e->getMessage());

            return [];
        }

        foreach ($banners as $banner) {
            if ($this->status($banner, $now) !== 'active' || !ProductImageProcessor::isValidName((string) $banner->desktop_image)) {
                continue;
            }

            $alts = $this->alts($banner);
            $mobile = (string) $banner->mobile_image;
            $out[] = [
                'desktop' => ProductImageProcessor::bannerUrl((string) $banner->desktop_image),
                'mobile' => ProductImageProcessor::isValidName($mobile) ? ProductImageProcessor::bannerUrl($mobile) : null,
                'link' => (string) $banner->link_url,
                'alt' => $alts[$locale] ?? (reset($alts) ?: ''),
            ];

            if (count($out) >= self::SHOWN_MAX) {
                break;
            }
        }

        return $out;
    }

    /** @return array<string,string> locale => text */
    public function alts(HomeBanner $banner): array
    {
        $data = json_decode((string) $banner->alt_text, true);

        return is_array($data) ? array_filter(array_map(fn ($v) => is_string($v) ? $v : '', $data), fn ($v) => $v !== '') : [];
    }

    /** Values of an empty form. */
    public function blankValues(): array
    {
        $order = 10;

        foreach ($this->all() as $banner) {
            $order = max($order, (int) $banner->sort_order + 10);
        }

        return ['enabled' => true, 'link' => '', 'starts' => '', 'ends' => '', 'sort' => (string) min($order, self::ORDER_MAX), 'alt' => []];
    }

    public function valuesOf(HomeBanner $banner): array
    {
        return [
            'enabled' => (int) $banner->is_enabled === 1,
            'link' => (string) $banner->link_url,
            'starts' => $this->toInput($banner->starts_at),
            'ends' => $this->toInput($banner->ends_at),
            'sort' => (string) (int) $banner->sort_order,
            'alt' => $this->alts($banner),
        ];
    }

    /**
     * @param array $input $_POST
     * @param array $files $_FILES
     * @return array{saved: bool, errors: array<string,string>, params: array<string,array>, warnings: string[], values: array}
     */
    public function save(array $input, array $files, ?HomeBanner $existing = null): array
    {
        $errors = [];
        $params = [];
        $warnings = [];
        $locales = $this->localization->formValues()['locales'];

        $values = [
            'enabled' => ($input['enabled'] ?? '') === '1',
            'link' => $this->text($input['link'] ?? ''),
            'starts' => $this->text($input['starts'] ?? ''),
            'ends' => $this->text($input['ends'] ?? ''),
            'sort' => $this->text($input['sort'] ?? ''),
            'alt' => [],
        ];

        if ($existing === null && count($this->all()) >= self::MAX_BANNERS) {
            $errors['form'] = 'error_banner_limit';
            $params['form'] = ['max' => self::MAX_BANNERS];
        }

        $link = $values['link'];

        if ($link !== '') {
            if (mb_strlen($link) > self::LINK_MAX) {
                $errors['link'] = 'error_banner_link_long';
                $params['link'] = ['max' => self::LINK_MAX];
            } elseif (!$this->validLink($link)) {
                $errors['link'] = 'error_banner_link_invalid';
            }
        }

        foreach ($locales as $code) {
            $alt = $this->text(is_array($input['alt'] ?? null) ? ($input['alt'][$code] ?? '') : '');
            $values['alt'][$code] = $alt;

            if (mb_strlen($alt) > self::ALT_MAX) {
                $errors['alt.' . $code] = 'error_banner_alt_long';
                $params['alt.' . $code] = ['max' => self::ALT_MAX];
            }
        }

        $starts = $this->parse($values['starts']);
        $ends = $this->parse($values['ends']);

        if ($values['starts'] !== '' && $starts === null) {
            $errors['starts'] = 'error_banner_date_invalid';
        }

        if ($values['ends'] !== '' && $ends === null) {
            $errors['ends'] = 'error_banner_date_invalid';
        }

        if ($starts !== null && $ends !== null && $ends <= $starts) {
            $errors['ends'] = 'error_banner_end_before_start';
        }

        // an end in the past is a manager's mistake, unless it is the stored value of an already finished banner
        if ($ends !== null && !isset($errors['ends']) && $ends < new \DateTimeImmutable()
            && ($existing === null || (string) $existing->ends_at !== $ends->format('Y-m-d H:i:s'))) {
            $errors['ends'] = 'error_banner_end_in_past';
        }

        $sort = $values['sort'];

        if ($sort === '') {
            $sort = $existing === null ? $this->blankValues()['sort'] : (string) (int) $existing->sort_order;
            $values['sort'] = $sort;
        }

        if (!preg_match('/^\d{1,4}$/', $sort) || (int) $sort > self::ORDER_MAX) {
            $errors['sort'] = 'error_banner_order_invalid';
            $params['sort'] = ['max' => self::ORDER_MAX];
        }

        $new = ['desktop' => null, 'mobile' => null];
        $desktopFile = $files['desktop_image'] ?? null;
        $mobileFile = $files['mobile_image'] ?? null;

        if ($existing === null && !ImageUploader::hasUpload($desktopFile)) {
            $errors['desktop_image'] = 'error_banner_desktop_required';
        }

        if ($errors === []) {
            foreach (['desktop' => $desktopFile, 'mobile' => $mobileFile] as $kind => $file) {
                if (!ImageUploader::hasUpload($file)) {
                    continue;
                }

                $size = self::SIZES[$kind];
                $result = $this->images->processBanner($file, $size['max_w'], $size['max_h'], $size['min_w'], $size['min_h']);

                if ($result['error'] !== null) {
                    $errors[$kind . '_image'] = $result['error'];
                    $params[$kind . '_image'] = ['min' => $size['min_w'] . '×' . $size['min_h'], 'size' => ProductImageProcessor::MAX_BYTES / 1048576];

                    continue;
                }

                $new[$kind] = $result['name'];
                $ratio = $result['width'] / max(1, $result['height']);

                if ($ratio < $size['ratio'][0] || $ratio > $size['ratio'][1]) {
                    $warnings[] = 'warning_banner_ratio_' . $kind;
                }
            }
        }

        if ($errors !== []) {
            $this->images->deleteBanner($new['desktop']);
            $this->images->deleteBanner($new['mobile']);

            return ['saved' => false, 'errors' => $errors, 'params' => $params, 'warnings' => [], 'values' => $values];
        }

        $banner = $existing ?? new HomeBanner();
        $oldDesktop = $existing ? (string) $existing->desktop_image : null;
        $oldMobile = $existing && $existing->mobile_image !== null ? (string) $existing->mobile_image : null;
        $removeMobile = ($input['remove_mobile'] ?? '') === '1' && $new['mobile'] === null;

        $alts = array_filter($values['alt'], fn ($v) => $v !== '');

        $banner->desktop_image = $new['desktop'] ?? $oldDesktop;
        $banner->mobile_image = $new['mobile'] ?? ($removeMobile ? null : $oldMobile);
        $banner->link_url = $link;
        $banner->alt_text = $alts === [] ? null : json_encode($alts, JSON_UNESCAPED_UNICODE);
        $banner->starts_at = $starts?->format('Y-m-d H:i:s');
        $banner->ends_at = $ends?->format('Y-m-d H:i:s');
        $banner->is_enabled = $values['enabled'] ? 1 : 0;
        $banner->sort_order = (int) $sort;

        try {
            $banner->save();
        } catch (\Throwable $e) {
            $this->images->deleteBanner($new['desktop']);
            $this->images->deleteBanner($new['mobile']);

            throw $e;
        }

        // the replaced pictures are not needed any more
        if ($new['desktop'] !== null) {
            $this->images->deleteBanner($oldDesktop);
        }

        if ($new['mobile'] !== null || $removeMobile) {
            $this->images->deleteBanner($oldMobile);
        }

        if ($banner->mobile_image === null) {
            $warnings[] = 'warning_banner_no_mobile';
        }

        return ['saved' => true, 'errors' => [], 'params' => [], 'warnings' => array_values(array_unique($warnings)), 'values' => $values];
    }

    public function toggle(HomeBanner $banner): void
    {
        $banner->is_enabled = (int) $banner->is_enabled === 1 ? 0 : 1;
        $banner->save();
    }

    public function delete(HomeBanner $banner): void
    {
        $desktop = (string) $banner->desktop_image;
        $mobile = $banner->mobile_image !== null ? (string) $banner->mobile_image : null;

        if ($banner->delete()) {
            $this->images->deleteBanner($desktop);
            $this->images->deleteBanner($mobile);
        }
    }

    /**
     * Saves the order of the list. $order: banner id => number. Unknown ids are ignored; every number must be 0..9999.
     */
    public function reorder(mixed $order): bool
    {
        if (!is_array($order) || $order === []) {
            return false;
        }

        foreach ($order as $value) {
            if (!is_string($value) || !preg_match('/^\d{1,4}$/', $value)) {
                return false;
            }
        }

        foreach ($this->all() as $banner) {
            $id = (string) (int) $banner->id;

            if (isset($order[$id]) && (int) $order[$id] !== (int) $banner->sort_order) {
                $banner->sort_order = (int) $order[$id];
                $banner->save();
            }
        }

        return true;
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value) ?? '') : '';
    }

    private function validLink(string $link): bool
    {
        if (preg_match('/[\x00-\x1f\x7f\s]/', $link)) {
            return false;
        }

        if ($link[0] === '/') {
            return !str_starts_with($link, '//');
        }

        return (bool) preg_match('#^https?://[^/\s]+#i', $link) && filter_var($link, FILTER_VALIDATE_URL) !== false;
    }

    private function parse(string $value): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }

        foreach (['!Y-m-d\TH:i', '!Y-m-d\TH:i:s', '!Y-m-d H:i:s'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $value);

            if ($date !== false && ($errors = \DateTimeImmutable::getLastErrors()) !== false && $errors['warning_count'] === 0 && $errors['error_count'] === 0) {
                return $date;
            }

            if ($date !== false && \DateTimeImmutable::getLastErrors() === false) {
                return $date;
            }
        }

        return null;
    }

    private function toInput(mixed $stored): string
    {
        $date = $stored !== null && $stored !== '' ? $this->parse((string) $stored) : null;

        return $date?->format('Y-m-d\TH:i') ?? '';
    }
}
