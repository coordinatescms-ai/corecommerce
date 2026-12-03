<?php

namespace App\Support\Queue;

/** Runs due jobs: `php bin/console queue:work` (cron every minute, or a supervised loop). */
class Worker
{
    public function __construct(private DatabaseQueue $queue, private JobRegistry $registry)
    {
    }

    /**
     * @return array{done:int,retried:int,failed:int}
     */
    public function work(int $limit = 50, string $queue = 'default'): array
    {
        $stats = ['done' => 0, 'retried' => 0, 'failed' => 0];

        for ($i = 0; $i < $limit; $i++) {
            $job = $this->queue->reserve($queue);

            if ($job === null) {
                break;
            }

            $handler = null;

            try {
                $handler = $this->registry->handler($job['type']);
                $handler->handle($job['payload']);
                $this->queue->complete($job['id']);
                $stats['done']++;
            } catch (\Throwable $e) {
                $final = $e instanceof UnrecoverableJobInterface || $job['attempts'] >= $job['max_attempts'] || $handler === null;
                \App\Logging\Logger::default()->error(sprintf('Job #%d (%s) failed', $job['id'], $job['type']), ['attempt' => $job['attempts'], 'exception' => $e]);

                if ($final) {
                    $this->queue->fail($job['id'], $e->getMessage());
                    $stats['failed']++;

                    if ($handler instanceof FailureAwareInterface) {
                        try {
                            $handler->failed($job['payload'], $e);
                        } catch (\Throwable $inner) {
                            \App\Logging\Logger::default()->error('Job failure callback failed', ['exception' => $inner]);
                        }
                    }
                } else {
                    $this->queue->release($job['id'], JobBackoff::delay($job['attempts']), $e->getMessage());
                    $stats['retried']++;
                }
            }
        }

        return $stats;
    }
}
