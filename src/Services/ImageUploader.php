<?php

namespace App\Services;

/**
 * Secure image upload.
 *
 * - the type is detected from the file CONTENT (finfo + getimagesize), the client-supplied name and
 *   MIME type are ignored;
 * - only JPEG, PNG and WebP up to MAX_BYTES, with a limit on the dimensions (decompression bombs);
 * - the image is decoded and written again with GD, which drops EXIF/ICC data and anything appended
 *   to the file (polyglots); the EXIF orientation of JPEGs is applied first;
 * - the stored name is random with a fixed extension: nothing from the user ends up in a path.
 */
class ImageUploader
{
    public const MAX_BYTES = 1048576;
    public const MAX_SIDE = 4096;
    public const MAX_PIXELS = 12000000;

    private const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public const ERROR_NONE = null;
    public const ERROR_SIZE = 'error_image_size';
    public const ERROR_TYPE = 'error_image_type';
    public const ERROR_INVALID = 'error_image_invalid';
    public const ERROR_DIMENSIONS = 'error_image_dimensions';
    public const ERROR_UPLOAD = 'error_image_upload';

    public function __construct(private string $baseDir)
    {
    }

    public static function hasUpload(mixed $file): bool
    {
        return is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    /**
     * @param mixed $file an entry of $_FILES
     * @return array{path: ?string, error: ?string} path is relative to the base dir, e.g. "categories/<32 hex>.webp";
     *         error is a translation key
     */
    public function store(mixed $file, string $directory): array
    {
        if (!preg_match('/^[a-z0-9_-]{1,40}$/', $directory)) {
            throw new \InvalidArgumentException('Invalid upload directory.');
        }

        $check = $this->inspect($file);

        if ($check['error'] !== null) {
            return ['path' => null, 'error' => $check['error']];
        }

        $target = $this->baseDir . DIRECTORY_SEPARATOR . $directory;

        if (!is_dir($target) && !@mkdir($target, 0755, true) && !is_dir($target)) {
            return ['path' => null, 'error' => self::ERROR_UPLOAD];
        }

        $name = bin2hex(random_bytes(16)) . '.' . $check['extension'];
        $destination = $target . DIRECTORY_SEPARATOR . $name;

        $error = $this->write($file['tmp_name'], $check['mime'], $destination);

        if ($error !== null) {
            return ['path' => null, 'error' => $error];
        }

        @chmod($destination, 0644);

        return ['path' => $directory . '/' . $name, 'error' => null];
    }

    /**
     * Removes a stored image. Only paths of the exact shape produced by store() are accepted.
     */
    public function delete(?string $path): void
    {
        if ($path === null || !self::isValidPath($path)) {
            return;
        }

        $file = $this->baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);

        if (is_file($file)) {
            @unlink($file);
        }
    }

    public static function isValidPath(string $path): bool
    {
        return (bool) preg_match('#^[a-z0-9_-]{1,40}/[a-f0-9]{32}\.(jpg|png|webp)$#', $path);
    }

    /**
     * @return array{error: ?string, mime?: string, extension?: string}
     */
    private function inspect(mixed $file): array
    {
        if (!is_array($file) || !isset($file['error'], $file['tmp_name'], $file['size']) || is_array($file['error'])) {
            return ['error' => self::ERROR_UPLOAD];
        }

        switch ((int) $file['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return ['error' => self::ERROR_SIZE];
            default:
                return ['error' => self::ERROR_UPLOAD];
        }

        $tmp = (string) $file['tmp_name'];

        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return ['error' => self::ERROR_UPLOAD];
        }

        $size = filesize($tmp);

        if ($size === false || $size === 0) {
            return ['error' => self::ERROR_INVALID];
        }

        if ($size > self::MAX_BYTES) {
            return ['error' => self::ERROR_SIZE];
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmp);

        if (!isset(self::TYPES[$mime])) {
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

        return ['error' => null, 'mime' => $mime, 'extension' => self::TYPES[$mime]];
    }

    /**
     * @return ?string translation key of the error, null on success
     */
    private function write(string $source, string $mime, string $destination): ?string
    {
        if (!function_exists('imagecreatefromstring') || ($mime === 'image/webp' && !function_exists('imagewebp'))) {
            // GD cannot handle this type here: keep the original, which has been verified above.
            return move_uploaded_file($source, $destination) ? null : self::ERROR_UPLOAD;
        }

        $image = $this->decode($source, $mime);

        if ($image === null) {
            // The header looked fine but the pixel data is broken or truncated.
            return self::ERROR_INVALID;
        }

        if ($mime === 'image/jpeg') {
            $image = $this->applyOrientation($image, $source);
        }

        $saved = match ($mime) {
            'image/jpeg' => imagejpeg($image, $destination, 85),
            'image/png' => imagepng($image, $destination, 6),
            'image/webp' => imagewebp($image, $destination, 85),
        };

        imagedestroy($image);

        if (!$saved) {
            @unlink($destination);

            return self::ERROR_UPLOAD;
        }

        return null;
    }

    private function decode(string $source, string $mime): ?\GdImage
    {
        $data = @file_get_contents($source);

        if ($data === false) {
            return null;
        }

        $image = @imagecreatefromstring($data);

        if (!$image instanceof \GdImage) {
            return null;
        }

        if ($mime !== 'image/jpeg') {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }

        return $image;
    }

    private function applyOrientation(\GdImage $image, string $source): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($source);
        $orientation = (int) ($exif['Orientation'] ?? 1);

        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => false,
        };

        if ($rotated instanceof \GdImage) {
            imagedestroy($image);

            return $rotated;
        }

        return $image;
    }
}
