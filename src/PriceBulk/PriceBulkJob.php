<?php

namespace App\PriceBulk;

use App\Support\Queue\DatabaseQueue;
use App\Support\Queue\FailureAwareInterface;
use App\Support\Queue\JobHandlerInterface;

/**
 * Background job of a bulk price change (or of its rollback). It works for a limited time and, when the selection
 * is not finished, hands the rest to a new job, so no job holds its reservation for long.
 */
class PriceBulkJob implements JobHandlerInterface, FailureAwareInterface
{
    public function __construct(private PriceBulkService $service, private DatabaseQueue $queue, private bool $rollback)
    {
    }

    public function handle(array $payload): void
    {
        $batch = (int) ($payload['batch'] ?? 0);
        $finished = $this->rollback
            ? $this->service->processRollback($batch, PriceBulkService::JOB_BUDGET)
            : $this->service->process($batch, PriceBulkService::JOB_BUDGET);

        if (!$finished) {
            $this->queue->push($this->rollback ? PriceBulkService::JOB_ROLLBACK : PriceBulkService::JOB_APPLY, ['batch' => $batch]);
        }
    }

    public function failed(array $payload, \Throwable $error): void
    {
        $this->service->markFailed((int) ($payload['batch'] ?? 0), $error->getMessage());
    }
}
