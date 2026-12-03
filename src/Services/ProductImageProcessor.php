<?php

namespace App\Services;

/**
 * Turns an uploaded photo into three WebP copies:
 *   products/original/<name>.webp  - enlarged view (at most the "large" size of the media settings)
 *   products/medium/<name>.webp    - product cards
 *   products/thumb/<name>.webp     - admin panel
 * The type is detected from the file CONTENT, the image is decoded and written again (EXIF/ICC data and
 * anything appended to the file are dropped, the EXIF orientation is applied), the name is random.
 * Photos are never enlarged. The watermark (if enabled) goes on original and medium, not on the thumbnail.
 */
class ProductImageProcessor
{
    public const MAX_BYTES = 5242880;
    public const MAX_SIDE = 6000;
    public const MAX_PIXELS = 16000000;
    public const FOLDERS = ['original', 'medium', 'thumb'];

    private const TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    private const BASE = 'products';

    public const ERROR_SIZE = 'error_image_size';
    public const ERROR_TYPE = 'error_image_type';
    public const ERROR_INVALID = 'error_image_invalid';
    public const ERROR_DIMENSIONS = 'error_product_image_dimensions';
    public const ERROR_UPLOAD = 'error_image_upload';

    public function __construct(private MediaSettingsService $media, private string $uploadsDir)
    {
    }

    public static function isValidName(string $name): bool
    {
        return (bool) preg_match('/^[a-f0-9]{32}$/', $name);
    }

    /** Public URL of a stored copy. */
    public static function url(string $name, string $folder): string
    {
        return '/uploads/' . self::BASE . '/' . $folder . '/' . $name . '.webp';
    }

    /**
     * @param mixed $file one entry of $_FILES (a single file)
     * @return array{name: ?string, error: ?string} name = 32 hex characters, error = translation key
     */
    public function process(mixed $file): array
    {
        $check = $this->inspect($file);

        if ($check['error'] !== null) {
            return ['name' => null, 'error' => $check['error']];
        }

        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            return ['name' => null, 'error' => self::ERROR_UPLOAD];
        }

        $source = $this->decode((string) $file['tmp_name'], $check['mime']);

        if ($source === null) {
            return ['name' => null, 'error' => self::ERROR_INVALID];
        }

        $settings = $this->media->load();
        $logo = $settings->watermarkEnabled ? $this->loadLogo($settings) : null;
        $name = bin2hex(random_bytes(16));
        $written = [];

        $variants = [
            'original' => [$settings->largeWidth, $settings->largeHeight, true],
            'medium' => [$settings->mediumWidth, $settings->mediumHeight, true],
            'thumb' => [$settings->thumbWidth, $settings->thumbHeight, false],
        ];

        try {
            foreach ($variants as $folder => [$width, $height, $mark]) {
                $directory = $this->uploadsDir . DIRECTORY_SEPARATOR . self::BASE . DIRECTORY_SEPARATOR . $folder;

                if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
                    throw new \RuntimeException('mkdir');
                }

                $image = $this->resize($source, $width, $height, $settings->keepProportions);

                if ($mark && $logo !== null) {
                    $this->watermark($image, $logo, $settings->watermarkPosition);
                }

                $target = $directory . DIRECTORY_SEPARATOR . $name . '.webp';
                $saved = imagewebp($image, $target, $settings->quality);
                imagedestroy($image);

                if (!$saved) {
                    throw new \RuntimeException('write');
                }

                $written[] = $target;
                @chmod($target, 0644);
            }
        } catch (\Throwable) {
            foreach ($written as $file) {
                @unlink($file);
            }

            return ['name' => null, 'error' => self::ERROR_UPLOAD];
        } finally {
            imagedestroy($source);

            if ($logo !== null) {
                imagedestroy($logo);
            }
        }

        return ['name' => $name, 'error' => null];
    }

    /**
     * A banner of the home page: the same checks, decoding and WebP quality (settings "Media") as for product photos,
     * but one copy in uploads/banners/<name>.webp, never enlarged, no watermark, no cropping (the page crops with CSS).
     * Too small pictures are refused (they would be blurry when stretched).
     *
     * @param mixed $file one entry of $_FILES
     * @return array{name: ?string, error: ?string, width: int, height: int} width/height of the uploaded picture
     */
    public function processBanner(mixed $file, int $maxWidth, int $maxHeight, int $minWidth, int $minHeight): array
    {
        $fail = static fn (string $error): array => ['name' => null, 'error' => $error, 'width' => 0, 'height' => 0];
        $check = $this->inspect($file);

        if ($check['error'] !== null) {
            return $fail($check['error']);
        }

        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            return $fail(self::ERROR_UPLOAD);
        }

        $source = $this->decode((string) $file['tmp_name'], $check['mime']);

        if ($source === null) {
            return $fail(self::ERROR_INVALID);
        }

        $width = imagesx($source);
        $height = imagesy($source);

        if ($width < $minWidth || $height < $minHeight) {
            imagedestroy($source);

            return $fail('error_banner_image_small');
        }

        $directory = $this->uploadsDir . DIRECTORY_SEPARATOR . 'banners';
        $name = bin2hex(random_bytes(16));
        $target = $directory . DIRECTORY_SEPARATOR . $name . '.webp';
        $image = null;

        try {
            if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new \RuntimeException('mkdir');
            }

            $image = $this->resize($source, $maxWidth, $maxHeight, true);

            if (!imagewebp($image, $target, $this->media->load()->quality)) {
                throw new \RuntimeException('write');
            }

            @chmod($target, 0644);
        } catch (\Throwable) {
            @unlink($target);

            return $fail(self::ERROR_UPLOAD);
        } finally {
            imagedestroy($source);

            if ($image instanceof \GdImage) {
                imagedestroy($image);
            }
        }

        return ['name' => $name, 'error' => null, 'width' => $width, 'height' => $height];
    }

    /** Public URL of a banner picture. */
    public static function bannerUrl(string $name): string
    {
        return '/uploads/banners/' . $name . '.webp';
    }

    /** Removes a banner picture (only names of the exact shape produced by processBanner()). */
    public function deleteBanner(?string $name): void
    {
        if ($name === null || !self::isValidName($name)) {
            return;
        }

        $file = $this->uploadsDir . DIRECTORY_SEPARATOR . 'banners' . DIRECTORY_SEPARATOR . $name . '.webp';

        if (is_file($file)) {
            @unlink($file);
        }
    }

    /** Removes the three copies of a photo. Only names of the exact shape produced by process() are accepted. */
    public function delete(string $name): void
    {
        if (!self::isValidName($name)) {
            return;
        }

        foreach (self::FOLDERS as $folder) {
            $file = $this->uploadsDir . DIRECTORY_SEPARATOR . self::BASE . DIRECTORY_SEPARATOR . $folder . DIRECTORY_SEPARATOR . $name . '.webp';

            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * @return array{error: ?string, mime?: string}
     */
    private function inspect(mixed $file): array
    {
        if (!is_array($file) || !isset($file['error'], $file['tmp_name'], $file['size']) || is_array($file['error'])) {
            return ['error' => self::ERROR_UPLOAD];
        }

        if (in_array((int) $file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return ['error' => self::ERROR_SIZE];
        }

        if ((int) $file['error'] !== UPLOAD_ERR_OK) {
            return ['error' => self::ERROR_UPLOAD];
        }

        $tmp = (string) $file['tmp_name'];

        if ($tmp === '' || !$this->isUploaded($tmp)) {
            return ['error' => self::ERROR_UPLOAD];
        }
        $size = is_file($tmp) ? filesize($tmp) : false;
        $size = filesize($tmp);

        if ($size === false || $size === 0) {
            return ['error' => self::ERROR_INVALID];
        }

        if ($size > self::MAX_BYTES) {
            return ['error' => self::ERROR_SIZE];
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);

        if (!in_array($mime, self::TYPES, true)) {
            return ['error' => self::ERROR_TYPE];
        }

        $info = @getimagesize($tmp);

        if ($info === false || ($info['mime'] ?? '') !== $mime) {
            return ['error' => self::ERROR_INVALID];
        }

        [$width, $height] = $info;

        if ($width < 1 || $height < 1 || $width > self::MAX_SIDE || $height > self::MAX_SIDE || $width * $height > self::MAX_PIXELS) {
            return ['error' => self::ERROR_DIMENSIONS];
        }

        return ['error' => null, 'mime' => $mime];
    }

    private function decode(string $path, string $mime): ?\GdImage
    {
        $data = @file_get_contents($path);
        $image = $data !== false ? @imagecreatefromstring($data) : false;

        if (!$image instanceof \GdImage) {
            return null;
        }

        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
            $rotated = match ($orientation) {
                3 => imagerotate($image, 180, 0),
                6 => imagerotate($image, -90, 0),
                8 => imagerotate($image, 90, 0),
                default => false,
            };

            if ($rotated instanceof \GdImage) {
                imagedestroy($image);
                $image = $rotated;
            }
        }

        return $image;
    }

    /**
     * keep = fit into the box keeping the proportions (never enlarged); otherwise the photo is scaled
     * to cover the box and cropped around the centre (never enlarged either: a small photo gives a smaller box).
     */
    private function resize(\GdImage $source, int $boxWidth, int $boxHeight, bool $keep): \GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);

        if ($keep) {
            $scale = min($boxWidth / $width, $boxHeight / $height, 1);
            $targetW = max(1, (int) round($width * $scale));
            $targetH = max(1, (int) round($height * $scale));
            $srcX = $srcY = 0;
            $srcW = $width;
            $srcH = $height;
        } else {
            $scale = max($boxWidth / $width, $boxHeight / $height);

            if ($scale > 1) {
                $scale = 1;
                $targetW = min($boxWidth, $width);
                $targetH = min($boxHeight, $height);
            } else {
                $targetW = $boxWidth;
                $targetH = $boxHeight;
            }

            $srcW = min($width, (int) round($targetW / $scale));
            $srcH = min($height, (int) round($targetH / $scale));
            $srcX = (int) floor(($width - $srcW) / 2);
            $srcY = (int) floor(($height - $srcH) / 2);
        }

        $target = imagecreatetruecolor($targetW, $targetH);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        imagecopyresampled($target, $source, 0, 0, $srcX, $srcY, $targetW, $targetH, $srcW, $srcH);

        return $target;
    }

    private function loadLogo(MediaSettings $settings): ?\GdImage
    {
        $file = $this->media->logoFile($settings->watermarkLogo);

        if ($file === null) {
            return null;
        }

        $logo = @imagecreatefromstring((string) file_get_contents($file));

        if (!$logo instanceof \GdImage) {
            return null;
        }

        imagealphablending($logo, false);
        imagesavealpha($logo, true);

        return $logo;
    }

    /** The logo takes about 20% of the photo width (at most 40% of the height), with a margin of 2%. */
    private function watermark(\GdImage $image, \GdImage $logo, string $position): void
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $logoW = imagesx($logo);
        $logoH = imagesy($logo);

        $scale = min(($width * 0.2) / $logoW, ($height * 0.4) / $logoH, 1);
        $targetW = max(1, (int) round($logoW * $scale));
        $targetH = max(1, (int) round($logoH * $scale));
        $margin = max(4, (int) round($width * 0.02));

        $x = match ($position) {
            'top-left', 'bottom-left' => $margin,
            'center' => (int) round(($width - $targetW) / 2),
            default => $width - $targetW - $margin,
        };
        $y = match ($position) {
            'top-left', 'top-right' => $margin,
            'center' => (int) round(($height - $targetH) / 2),
            default => $height - $targetH - $margin,
        };

        $x = max(0, $x);
        $y = max(0, $y);

        imagealphablending($image, true);
        imagecopyresampled($image, $logo, $x, $y, 0, 0, $targetW, $targetH, $logoW, $logoH);
        imagealphablending($image, false);
    }

    /** Overridable so that tests can use ordinary files. */
    protected function isUploaded(string $tmp): bool
    {
        return is_uploaded_file($tmp);
    }
}
