<?php

namespace App\Services;

use CoreCommerce\Core\TransactionManager;

/**
 * Validation and saving of the "General" settings: basic store information, phone masks,
 * browser/system icons, header logo and the Open Graph image.
 * Errors are translation keys indexed by field; their parameters are returned separately.
 */
class GeneralSettingsService
{
    public const PREFIX = 'general.';
    public const DIRECTORY = 'settings';

    public const NAME_MAX = 100;
    public const LEGAL_NAME_MAX = 200;
    public const SLOGAN_MAX = 160;
    public const COPYRIGHT_MAX = 255;
    public const MAINTENANCE_MESSAGE_MAX = 1000;
    public const SITE_URL_MAX = 255;
    public const PHONE_MASK_MAX = 30;
    public const PHONE_MASKS_MAX_LINES = 250;

    /** Upload fields: allowed formats and the maximum size in bytes. */
    public const FILES = [
        'favicon' => ['formats' => ['ico', 'png'], 'max' => 307200],
        'apple_touch_icon' => ['formats' => ['png'], 'max' => 307200],
        'android_icon_192' => ['formats' => ['png'], 'max' => 512000],
        'android_icon_512' => ['formats' => ['png'], 'max' => 512000],
        'logo' => ['formats' => ['svg', 'png'], 'max' => 512000],
        'og_image' => ['formats' => ['png', 'jpg'], 'max' => 1048576],
    ];

    private const ACCEPT = [
        'ico' => '.ico,image/x-icon,image/vnd.microsoft.icon',
        'png' => '.png,image/png',
        'jpg' => '.jpg,.jpeg,image/jpeg',
        'svg' => '.svg,image/svg+xml',
    ];

    private const UNSAFE_SVG = [
        '/<!DOCTYPE|<!ENTITY|<\?xml-stylesheet/i',
        '/<\s*(script|foreignObject|iframe|object|embed|audio|video|animate|set|handler)\b/i',
        '/\bon[a-z]+\s*=/i',
        '/javascript\s*:|vbscript\s*:|data\s*:\s*text\/html/i',
        '/@import/i',
        '/(?:xlink:)?href\s*=\s*["\']\s*(?!#|data:image\/(?:png|jpe?g|gif|webp);base64,)/i',
        '/url\(\s*["\']?\s*(?:https?:|\/\/|data:|javascript:)/i',
    ];

    public function __construct(private SettingsService $settings, private string $uploadsDir, private string $defaultName, private ?CurrencyService $currencies = null)
    {
    }

    /**
     * Form values from the stored settings (file fields hold the stored relative path or null).
     *
     * @return array<string,mixed>
     */
    public function formValues(): array
    {
        $stored = $this->settings->all();
        $get = fn (string $key, string $default = ''): string => ($stored[self::PREFIX . $key] ?? null) !== null ? (string) $stored[self::PREFIX . $key] : $default;

        $values = [
            'store_name' => $get('store_name', $this->defaultName),
            'legal_name' => $get('legal_name'),
            'slogan' => $get('slogan'),
            'copyright' => $get('copyright'),
            'site_url' => $get('site_url'),
            'maintenance_message' => $get('maintenance_message'),
            'phone_mask' => $get('phone_mask'),
            'phone_masks' => $get('phone_masks'),
        ];

        $format = $this->currencies?->current();
        $values['currency_position'] = $format?->position ?? 'before';
        $values['currency_space'] = $format?->space ?? false;
        $values['currency_decimal'] = CurrencyService::decimalKey($format?->decimal ?? '.');
        $values['currency_thousands'] = CurrencyService::thousandsKey($format?->thousands ?? ',');
        $values['currency_decimals'] = (string) ($format?->decimals ?? 2);

        foreach (array_keys(self::FILES) as $field) {
            $path = $stored[self::PREFIX . $field] ?? null;
            $values[$field] = is_string($path) && self::isValidPath($field, $path) && is_file($this->absolute($path)) ? $path : null;
        }

        return $values;
    }

    /** @return array<string,array{max_kb: int, accept: string, formats: string, extensions: string}> */
    public static function fileRules(): array
    {
        $rules = [];

        foreach (self::FILES as $field => $spec) {
            $rules[$field] = [
                'max_kb' => intdiv($spec['max'], 1024),
                'max_bytes' => $spec['max'],
                'accept' => implode(',', array_map(fn (string $f): string => self::ACCEPT[$f], $spec['formats'])),
                'formats' => '.' . implode(', .', $spec['formats']),
                'extensions' => implode(',', array_merge(...array_map(fn (string $f): array => $f === 'jpg' ? ['jpg', 'jpeg'] : [$f], $spec['formats']))),
            ];
        }

        return $rules;
    }

    public static function isValidPath(string $field, string $path): bool
    {
        if (!isset(self::FILES[$field])) {
            return false;
        }

        $extensions = implode('|', self::FILES[$field]['formats']);

        return (bool) preg_match('#^' . self::DIRECTORY . '/' . preg_quote($field, '#') . '-[a-f0-9]{32}\.(' . $extensions . ')$#', $path);
    }

    /**
     * @param array $input raw $_POST
     * @param array $files raw $_FILES
     * @return array{saved: bool, errors: array<string,string>, params: array<string,array<string,mixed>>, values: array<string,mixed>}
     */
    public function save(array $input, array $files): array
    {
        $errors = [];
        $params = [];
        $current = $this->formValues();
        $text = fn (string $name): string => is_string($input[$name] ?? null) ? trim(str_replace("\0", '', $input[$name])) : '';
        $values = [];

        $values['store_name'] = $text('store_name');
        $values['legal_name'] = $text('legal_name');
        $values['slogan'] = $text('slogan');
        $values['copyright'] = $text('copyright');
        $values['site_url'] = $text('site_url');
        $values['maintenance_message'] = is_string($input['maintenance_message'] ?? null) ? trim(str_replace(["\0", "\r\n"], ['', "\n"], $input['maintenance_message'])) : '';
        $values['phone_mask'] = $text('phone_mask');
        $values['phone_masks'] = is_string($input['phone_masks'] ?? null) ? str_replace("\0", '', $input['phone_masks']) : '';

        $this->checkText($values['store_name'], 1, self::NAME_MAX, 'store_name', $errors, $params, true);
        $this->checkText($values['legal_name'], 0, self::LEGAL_NAME_MAX, 'legal_name', $errors, $params);
        $this->checkText($values['slogan'], 0, self::SLOGAN_MAX, 'slogan', $errors, $params);
        $this->checkText($values['copyright'], 0, self::COPYRIGHT_MAX, 'copyright', $errors, $params);

        $this->checkText($values['maintenance_message'], 0, self::MAINTENANCE_MESSAGE_MAX, 'maintenance_message', $errors, $params);

        if ($values['site_url'] !== '' && !self::isValidSiteUrl($values['site_url'])) {
            $errors['site_url'] = str_ends_with($values['site_url'], '/') ? 'error_general_site_url_slash' : 'error_general_site_url_invalid';
        }

        if ($values['phone_mask'] !== '' && !self::isValidMask($values['phone_mask'])) {
            $errors['phone_mask'] = 'error_general_phone_mask_invalid';
            $params['phone_mask'] = ['max' => self::PHONE_MASK_MAX];
        }

        $masks = $this->parseCountryMasks($values['phone_masks']);

        if ($masks['error'] !== null) {
            $errors['phone_masks'] = $masks['error'];
            $params['phone_masks'] = $masks['params'];
        } else {
            $values['phone_masks'] = $masks['normalized'];
        }

        $format = null;

        if ($this->currencies !== null) {
            $format = CurrencyService::validateFormat($input);
            $errors += $format['errors'];
            $values['currency_position'] = $format['values']['position'];
            $values['currency_space'] = $format['values']['space'];
            $values['currency_decimal'] = $format['values']['decimal'];
            $values['currency_thousands'] = $format['values']['thousands'];
            $values['currency_decimals'] = (string) $format['values']['decimals'];
        }

        $newFiles = [];
        $final = [];

        foreach (array_keys(self::FILES) as $field) {
            $values[$field] = $current[$field];
            $final[$field] = $current[$field];

            if (($input['remove_' . $field] ?? '') === '1') {
                $final[$field] = null;
            }

            if (ImageUploader::hasUpload($files[$field] ?? null)) {
                $stored = $this->storeFile($field, $files[$field]);

                if ($stored['error'] !== null) {
                    $errors[$field] = $stored['error'];
                    $params[$field] = $stored['params'];
                } else {
                    $newFiles[$field] = $stored['path'];
                    $final[$field] = $stored['path'];
                }
            }
        }

        if ($errors !== []) {
            foreach ($newFiles as $path) {
                $this->deleteFile($path);
            }

            return ['saved' => false, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        $rows = [
            self::PREFIX . 'store_name' => $values['store_name'],
            self::PREFIX . 'legal_name' => $values['legal_name'] !== '' ? $values['legal_name'] : null,
            self::PREFIX . 'slogan' => $values['slogan'] !== '' ? $values['slogan'] : null,
            self::PREFIX . 'copyright' => $values['copyright'] !== '' ? $values['copyright'] : null,
            self::PREFIX . 'site_url' => $values['site_url'] !== '' ? $values['site_url'] : null,
            self::PREFIX . 'maintenance_message' => $values['maintenance_message'] !== '' ? $values['maintenance_message'] : null,
            self::PREFIX . 'phone_mask' => $values['phone_mask'] !== '' ? $values['phone_mask'] : null,
            self::PREFIX . 'phone_masks' => $values['phone_masks'] !== '' ? $values['phone_masks'] : null,
        ];

        foreach ($final as $field => $path) {
            $rows[self::PREFIX . $field] = $path;
        }

        try {
            if ($format === null) {
                $this->settings->setMany($rows);
            } else {
                TransactionManager::transaction(function () use ($rows, $format, $input) {
                    $this->settings->setMany($rows);
                    $this->currencies->updateFormat($this->currencies->currentCode(), $format['values']['position'], $format['values']['space'], $format['values']['decimal'], $format['values']['thousands'], array_key_exists('currency_decimals', $input) ? $format['values']['decimals'] : null);
                });
            }
        } catch (\Throwable $e) {
            foreach ($newFiles as $path) {
                $this->deleteFile($path);
            }

            throw $e;
        }

        foreach ($current as $field => $old) {
            if (isset(self::FILES[$field]) && $old !== null && $old !== ($final[$field] ?? null)) {
                $this->deleteFile($old);
            }
        }

        foreach ($final as $field => $path) {
            $values[$field] = $path;
        }

        return ['saved' => true, 'errors' => [], 'params' => [], 'values' => $values];
    }

    /** http(s)://host[:port][/path] without a trailing slash, query or fragment. */
    public static function isValidSiteUrl(string $url): bool
    {
        if (strlen($url) > self::SITE_URL_MAX || str_ends_with($url, '/') || preg_match('/[\s?#]/', $url)) {
            return false;
        }

        $parts = parse_url($url);

        return $parts !== false
            && in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            && isset($parts['host']) && preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?$/', $parts['host'])
            && !array_intersect_key($parts, array_flip(['user', 'pass', 'query', 'fragment']));
    }

    /** A phone mask: digits, "+", spaces, brackets, "-", "." and at least one "#" (one digit). */
    public static function isValidMask(string $mask): bool
    {
        return mb_strlen($mask) <= self::PHONE_MASK_MAX && (bool) preg_match('/^[0-9+()\-. ]*#[0-9+()\-. #]*$/', $mask);
    }

    /**
     * "PL=+48 ### ### ###" per line → normalized text "PL=+48 ### ### ###".
     *
     * @return array{normalized: string, error: ?string, params: array<string,mixed>}
     */
    public function parseCountryMasks(string $raw): array
    {
        $lines = preg_split('/\R/', $raw) ?: [];
        $result = [];
        $count = 0;

        foreach ($lines as $index => $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $number = $index + 1;

            if (++$count > self::PHONE_MASKS_MAX_LINES) {
                return ['normalized' => '', 'error' => 'error_general_phone_masks_count', 'params' => ['max' => self::PHONE_MASKS_MAX_LINES]];
            }

            if (!preg_match('/^([A-Za-z]{2})\s*=\s*(.+)$/', $line, $m) || !self::isValidMask(trim($m[2]))) {
                return ['normalized' => '', 'error' => 'error_general_phone_masks_line', 'params' => ['line' => $number]];
            }

            $code = strtoupper($m[1]);

            if (isset($result[$code])) {
                return ['normalized' => '', 'error' => 'error_general_phone_masks_duplicate', 'params' => ['line' => $number, 'code' => $code]];
            }

            $result[$code] = trim($m[2]);
        }

        $normalized = [];

        foreach ($result as $code => $mask) {
            $normalized[] = $code . '=' . $mask;
        }

        return ['normalized' => implode("\n", $normalized), 'error' => null, 'params' => []];
    }

    /**
     * @param array<string,string> $errors
     * @param array<string,array<string,mixed>> $params
     */
    private function checkText(string $value, int $min, int $max, string $field, array &$errors, array &$params, bool $required = false): void
    {
        $length = mb_strlen($value);

        if ($required && $length === 0) {
            $errors[$field] = 'error_general_required';

            return;
        }

        if ($length > $max) {
            $errors[$field] = 'error_general_text_length';
            $params[$field] = ['max' => $max];
        }
    }

    /**
     * @return array{path: ?string, error: ?string, params: array<string,mixed>}
     */
    private function storeFile(string $field, mixed $file): array
    {
        $spec = self::FILES[$field];
        $fail = fn (string $key, array $params = []): array => ['path' => null, 'error' => $key, 'params' => $params];
        $sizeParams = ['size' => intdiv($spec['max'], 1024)];

        if (!is_array($file) || !isset($file['error'], $file['tmp_name'], $file['size']) || is_array($file['error'])) {
            return $fail('error_image_upload');
        }

        if (in_array((int) $file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return $fail('error_general_file_size', $sizeParams);
        }

        $tmp = (string) $file['tmp_name'];

        if ((int) $file['error'] !== UPLOAD_ERR_OK || $tmp === '' || !$this->isUploaded($tmp)) {
            return $fail('error_image_upload');
        }

        $size = filesize($tmp);

        if ($size === false || $size === 0) {
            return $fail('error_general_file_invalid');
        }

        if ($size > $spec['max']) {
            return $fail('error_general_file_size', $sizeParams);
        }

        $bytes = (string) file_get_contents($tmp);
        $format = self::detectFormat($bytes);

        if ($format === null || !in_array($format, $spec['formats'], true)) {
            return $fail('error_general_file_type', ['formats' => '.' . implode(', .', $spec['formats'])]);
        }

        $output = $bytes;

        if ($format === 'svg') {
            $error = self::checkSvg($bytes);

            if ($error !== null) {
                return $fail($error);
            }
        } elseif ($format === 'ico') {
            if (!self::checkIco($bytes)) {
                return $fail('error_general_file_invalid');
            }
        } else {
            $checked = $this->checkRaster($field, $format, $bytes);

            if ($checked['error'] !== null) {
                return $fail($checked['error'], $checked['params']);
            }

            $output = (string) $checked['bytes'];
        }

        $directory = $this->uploadsDir . DIRECTORY_SEPARATOR . self::DIRECTORY;

        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            return $fail('error_image_upload');
        }

        $name = $field . '-' . bin2hex(random_bytes(16)) . '.' . $format;
        $target = $directory . DIRECTORY_SEPARATOR . $name;

        if (file_put_contents($target, $output) === false) {
            return $fail('error_image_upload');
        }

        @chmod($target, 0644);

        return ['path' => self::DIRECTORY . '/' . $name, 'error' => null, 'params' => []];
    }

    public static function detectFormat(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'png';
        }

        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'jpg';
        }

        if (str_starts_with($bytes, "\x00\x00\x01\x00")) {
            return 'ico';
        }

        if (preg_match('/<svg[\s>]/i', substr($bytes, 0, 65536))) {
            return 'svg';
        }

        return null;
    }

    private static function checkIco(string $bytes): bool
    {
        $length = strlen($bytes);

        if ($length < 22) {
            return false;
        }

        $count = unpack('v', substr($bytes, 4, 2))[1];

        if ($count < 1 || $count > 64 || $length < 6 + 16 * $count) {
            return false;
        }

        for ($i = 0; $i < $count; $i++) {
            $entry = unpack('Vsize/Voffset', substr($bytes, 6 + 16 * $i + 8, 8));

            if ($entry['size'] < 1 || $entry['offset'] < 6 + 16 * $count || $entry['offset'] + $entry['size'] > $length) {
                return false;
            }
        }

        return true;
    }

    /** SVG is code: anything that could run a script or load an external resource is rejected. Returns an error key or null. */
    public static function checkSvg(string $svg): ?string
    {
        if (!mb_check_encoding($svg, 'UTF-8') || str_contains($svg, "\0")) {
            return 'error_general_file_invalid';
        }

        foreach (self::UNSAFE_SVG as $pattern) {
            if (preg_match($pattern, $svg)) {
                return 'error_general_svg_unsafe';
            }
        }

        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $loaded = $dom->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded || $dom->documentElement === null || strtolower($dom->documentElement->localName) !== 'svg') {
            return 'error_general_file_invalid';
        }

        return null;
    }

    /**
     * Decodes a PNG/JPEG, checks the dimensions and re-encodes it (drops metadata and anything appended to the file).
     *
     * @return array{bytes: ?string, error: ?string, params: array<string,mixed>}
     */
    private function checkRaster(string $field, string $format, string $bytes): array
    {
        $fail = fn (string $key, array $params = []): array => ['bytes' => null, 'error' => $key, 'params' => $params];
        $info = @getimagesizefromstring($bytes);
        $mime = $format === 'png' ? 'image/png' : 'image/jpeg';

        if ($info === false || ($info['mime'] ?? '') !== $mime || !function_exists('imagecreatefromstring')) {
            return $fail('error_general_file_invalid');
        }

        [$w, $h] = [(int) $info[0], (int) $info[1]];

        if ($w < 1 || $h < 1) {
            return $fail('error_general_file_invalid');
        }

        $dimensionError = $this->checkDimensions($field, $w, $h);

        if ($dimensionError !== null) {
            return $fail($dimensionError[0], $dimensionError[1]);
        }

        $image = @imagecreatefromstring($bytes);

        if (!$image instanceof \GdImage) {
            return $fail('error_general_file_invalid');
        }

        if ($format === 'png') {
            imagepalettetotruecolor($image);

            if ($field === 'apple_touch_icon' && self::hasTransparency($image, $w, $h)) {
                imagedestroy($image);

                return $fail('error_general_file_alpha');
            }

            imagealphablending($image, false);
            imagesavealpha($image, true);
        }

        ob_start();
        $ok = $format === 'png' ? imagepng($image, null, 6) : imagejpeg($image, null, 90);
        $out = (string) ob_get_clean();
        imagedestroy($image);

        return $ok && $out !== '' ? ['bytes' => $out, 'error' => null, 'params' => []] : $fail('error_general_file_invalid');
    }

    /** @return array{0: string, 1: array<string,mixed>}|null error key + parameters */
    private function checkDimensions(string $field, int $w, int $h): ?array
    {
        switch ($field) {
            case 'favicon':
                if ($w !== $h) {
                    return ['error_general_file_square', ['width' => 32, 'height' => 32]];
                }

                return $w < 16 || $w > 512 ? ['error_general_file_dimensions', ['min' => 16, 'max' => 512]] : null;
            case 'apple_touch_icon':
                return $w === 180 && $h === 180 ? null : ['error_general_file_exact', ['width' => 180, 'height' => 180]];
            case 'android_icon_192':
                return $w === 192 && $h === 192 ? null : ['error_general_file_exact', ['width' => 192, 'height' => 192]];
            case 'android_icon_512':
                return $w === 512 && $h === 512 ? null : ['error_general_file_exact', ['width' => 512, 'height' => 512]];
            case 'logo':
                return $w < 32 || $h < 16 || $w > 2000 || $h > 2000 ? ['error_general_file_dimensions', ['min' => 32, 'max' => 2000]] : null;
            case 'og_image':
                if ($w < 600 || $h < 315 || $w > 4000 || $h > 4000) {
                    return ['error_general_file_dimensions', ['min' => 600, 'max' => 4000]];
                }

                $ratio = $w / $h;

                return $ratio < 1.6 || $ratio > 2.2 ? ['error_general_file_ratio', ['width' => 1200, 'height' => 630]] : null;
        }

        return null;
    }

    private static function hasTransparency(\GdImage $image, int $w, int $h): bool
    {
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if (((imagecolorat($image, $x, $y) >> 24) & 0x7F) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    private function absolute(string $path): string
    {
        return $this->uploadsDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    private function deleteFile(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        $field = strstr($path, '-', true);
        $field = $field === false ? '' : substr($field, strlen(self::DIRECTORY) + 1);

        if (!self::isValidPath($field, $path)) {
            return;
        }

        $file = $this->absolute($path);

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
