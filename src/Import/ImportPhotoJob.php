<?php

declare(strict_types=1);

namespace App\Import;

use App\Support\Queue\JobHandlerInterface;

/**
 * One slice of the photo stage of an import, run by cron. It works for SLICE_SECONDS and, when photos are left,
 * queues the next slice: a large catalogue never exceeds the time limit of a cron task.
 */
final class ImportPhotoJob implements JobHandlerInterface
{
    public const SLICE_SECONDS = 45.0;

    public function __construct(private ProductImportService $imports, private ImportPhotoQueue $queue, private float $seconds = self::SLICE_SECONDS)
    {
    }

    public function handle(array $payload): void
    {
        $id = (int) ($payload['import_id'] ?? 0);
        $deadline = microtime(true) + $this->seconds;

        do {
            $state = $id > 0 ? $this->imports->step($id) : null;

            // gone, finished or cancelled: nothing more to do
            if ($state === null || !$state['active'] || $state['phase'] !== 'images') {
                return;
            }

            if ($state['busy'] ?? false) {
                // an open page is loading the photos of this import right now
                $this->queue->push($id, 30);

                return;
            }
        } while (microtime(true) < $deadline);

        $this->queue->push($id);
    }
}
