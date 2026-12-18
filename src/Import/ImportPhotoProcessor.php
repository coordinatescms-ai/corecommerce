<?php

declare(strict_types=1);

namespace App\Import;

use App\Services\ProductImageProcessor;

/**
 * The product photo processor (checks, three WebP copies, watermark, the "Media" settings) for a file that the server itself
 * downloaded, not one that came in an upload: the only difference is that the file is not a PHP upload.
 */
final class ImportPhotoProcessor extends ProductImageProcessor
{
    protected function isUploaded(string $tmp): bool
    {
        return is_file($tmp);
    }
}
