<?php

namespace App\Services;

/**
 * Validation and saving of the "Multimedia" settings (sizes, quality, watermark).
 * Errors are translation keys indexed by field.
 */
class MediaSettingsService
{
    public const SIZE_RANGES = [
        'thumb' => [50, 1000],
        'medium' => [100, 3000],
        'large' => [200, 6000],
    ];
    public const QUALITY_MIN = 40;
    public const QUALITY_MAX = 100;
    public const LOGO_MAX_BYTES = 2097152;
    public const LOGO_MAX_SIDE = 2000;
    private const LOGO_DIRECTORY = 'settings';

    public function __construct(private SettingsService $settings, private string $uploadsDir)
    {
    }

    public function load(): MediaSettings
    {
        return MediaSettings::fromStored($this->settings->all());
    }

    /** Absolute path of the stored watermark logo, null when none (or the file is gone). */
    public function logoFile(?string $logo): ?string
    {
        if ($logo === null || !self::isValidLogoPath($logo)) {
            return null;
        }

        $file = $this->uploadsDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $logo);

        return is_file($file) ? $file : null;
    }

    public static function isValidLogoPath(string $path): bool
    {
        return (bool) preg_match('#^settings/watermark-[a-f0-9]{32}\.png$#', $path);
    }

    /**
     * Form values for the page from the stored settings.
     *
     * @return array<string,mixed>
     */
    public function formValues(): array
    {
        $m = $this->load();

        return [
            'thumb_width' => (string) $m->thumbWidth, 'thumb_height' => (string) $m->thumbHeight,
            'medium_width' => (string) $m->mediumWidth, 'medium_height' => (string) $m->mediumHeight,
            'large_width' => (string) $m->largeWidth, 'large_height' => (string) $m->largeHeight,
            'quality' => (string) $m->quality,
            'keep_proportions' => $m->keepProportions,
            'watermark_enabled' => $m->watermarkEnabled,
            'watermark_position' => $m->watermarkPosition,
            'watermark_logo' => $this->logoFile($m->watermarkLogo) !== null ? $m->watermarkLogo : null,
        ];
    }

    /**
     * @param array $input raw $_POST
     * @param mixed $logoFile $_FILES['watermark_logo'] (or null)
     * @return array{saved: bool, errors: array<string,string>, values: array<string,mixed>}
     */
    public function save(array $input, mixed $logoFile): array
    {
        $errors = [];
        $current = $this->load();
        $values = ['watermark_logo' => $this->logoFile($current->watermarkLogo) !== null ? $current->watermarkLogo : null];

        foreach (self::SIZE_RANGES as $name => [$min, $max]) {
            foreach (['width', 'height'] as $side) {
                $field = $name . '_' . $side;
                $raw = is_string($input[$field] ?? null) ? trim($input[$field]) : '';
                $values[$field] = $raw;

                if (!preg_match('/^\d{1,5}$/', $raw) || (int) $raw < $min || (int) $raw > $max) {
                    $errors[$field] = 'error_media_size_range';
                }
            }
        }

        foreach (['width', 'height'] as $side) {
            $ok = !isset($errors['thumb_' . $side]) && !isset($errors['medium_' . $side]) && !isset($errors['large_' . $side]);

            if ($ok && !((int) $values['thumb_' . $side] <= (int) $values['medium_' . $side] && (int) $values['medium_' . $side] <= (int) $values['large_' . $side])) {
                $errors['large_' . $side] = 'error_media_size_order';
            }
        }

        $qualityRaw = is_string($input['quality'] ?? null) ? trim($input['quality']) : '';
        $values['quality'] = $qualityRaw;

        if (!preg_match('/^\d{1,3}$/', $qualityRaw) || (int) $qualityRaw < self::QUALITY_MIN || (int) $qualityRaw > self::QUALITY_MAX) {
            $errors['quality'] = 'error_media_quality_invalid';
        }

        $values['keep_proportions'] = ($input['keep_proportions'] ?? '') === '1';
        $values['watermark_enabled'] = ($input['watermark_enabled'] ?? '') === '1';

        $position = is_string($input['watermark_position'] ?? null) ? $input['watermark_position'] : '';
        $values['watermark_position'] = $position;

        if (!in_array($position, MediaSettings::POSITIONS, true)) {
            $errors['watermark_position'] = 'error_media_position_invalid';
        }

        $removeLogo = ($input['remove_logo'] ?? '') === '1';
        $newLogo = null;

        if (ImageUploader::hasUpload($logoFile)) {
            $stored = $this->storeLogo($logoFile);

            if ($stored['error'] !== null) {
                $errors['watermark_logo'] = $stored['error'];
            } else {
                $newLogo = $stored['path'];
            }
        }

        $logo = $newLogo ?? ($removeLogo ? null : $values['watermark_logo']);

        if ($values['watermark_enabled'] && $logo === null && !isset($errors['watermark_logo'])) {
            $errors['watermark_logo'] = 'error_media_logo_required';
        }

        if ($errors !== []) {
            $this->deleteLogo($newLogo);

            return ['saved' => false, 'errors' => $errors, 'values' => $values];
        }

        $old = $values['watermark_logo'];

        try {
            $this->settings->setMany([
                'media.thumb_width' => $values['thumb_width'], 'media.thumb_height' => $values['thumb_height'],
                'media.medium_width' => $values['medium_width'], 'media.medium_height' => $values['medium_height'],
                'media.large_width' => $values['large_width'], 'media.large_height' => $values['large_height'],
                'media.quality' => $values['quality'],
                'media.keep_proportions' => $values['keep_proportions'] ? '1' : '0',
                'media.watermark_enabled' => $values['watermark_enabled'] ? '1' : '0',
                'media.watermark_position' => $position,
                'media.watermark_logo' => $logo,
            ]);
        } catch (\Throwable $e) {
            $this->deleteLogo($newLogo);

            throw $e;
        }

        if ($old !== null && $old !== $logo) {
            $this->deleteLogo($old);
        }

        $values['watermark_logo'] = $logo;

        return ['saved' => true, 'errors' => [], 'values' => $values];
    }

    /**
     * @return array{path: ?string, error: ?string}
     */
    private function storeLogo(mixed $file): array
    {
        if (!is_array($file) || !isset($file['error'], $file['tmp_name'], $file['size']) || is_array($file['error'])) {
            return ['path' => null, 'error' => 'error_image_upload'];
        }

        if (in_array((int) $file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return ['path' => null, 'error' => 'error_media_logo_size'];
        }

        $tmp = (string) $file['tmp_name'];

        if ((int) $file['error'] !== UPLOAD_ERR_OK || $tmp === '' || !$this->isUploaded($tmp)) {
            return ['path' => null, 'error' => 'error_image_upload'];
        }

        $size = filesize($tmp);

        if ($size === false || $size === 0) {
            return ['path' => null, 'error' => 'error_media_logo_invalid'];
        }

        if ($size > self::LOGO_MAX_BYTES) {
            return ['path' => null, 'error' => 'error_media_logo_size'];
        }

        if ((string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) !== 'image/png') {
            return ['path' => null, 'error' => 'error_media_logo_type'];
        }

        $info = @getimagesize($tmp);

        if ($info === false || ($info['mime'] ?? '') !== 'image/png') {
            return ['path' => null, 'error' => 'error_media_logo_invalid'];
        }

        if ($info[0] < 1 || $info[1] < 1 || $info[0] > self::LOGO_MAX_SIDE || $info[1] > self::LOGO_MAX_SIDE) {
            return ['path' => null, 'error' => 'error_media_logo_dimensions'];
        }

        $image = function_exists('imagecreatefromstring') ? @imagecreatefromstring((string) file_get_contents($tmp)) : false;

        if (!$image instanceof \GdImage) {
            return ['path' => null, 'error' => 'error_media_logo_invalid'];
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        $directory = $this->uploadsDir . DIRECTORY_SEPARATOR . self::LOGO_DIRECTORY;

        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            imagedestroy($image);

            return ['path' => null, 'error' => 'error_image_upload'];
        }

        $name = 'watermark-' . bin2hex(random_bytes(16)) . '.png';
        $saved = imagepng($image, $directory . DIRECTORY_SEPARATOR . $name, 6);
        imagedestroy($image);

        if (!$saved) {
            return ['path' => null, 'error' => 'error_image_upload'];
        }

        @chmod($directory . DIRECTORY_SEPARATOR . $name, 0644);

        return ['path' => self::LOGO_DIRECTORY . '/' . $name, 'error' => null];
    }

    private function deleteLogo(?string $path): void
    {
        if ($path === null || !self::isValidLogoPath($path)) {
            return;
        }

        $file = $this->uploadsDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);

        if (is_file($file)) {
            @unlink($file);
        }
    }

    /** Overridable so that tests can use ordinary files. */
    protected function isUploaded(string $tmp): bool
    {
        return is_uploaded_file($tmp);
    }
}
