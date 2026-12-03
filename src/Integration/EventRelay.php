<?php

declare(strict_types=1);

namespace App\Integration;

use App\Support\Queue\QueueInterface;
use CoreCommerce\Core\Hooks\HookService;

/**
 * From events to the job queue: the way an adapter plugin learns what happened WITHOUT slowing the shop down or losing a change.
 *
 *   $relay->subscribe('acme-wms.push', [InventoryEvents::MOVEMENT]);
 *   $jobs->register('acme-wms.push', fn () => new PushToAcmeJob(...));     // a JobHandlerInterface: calls the outside system
 *
 * The listener only puts a job {topic, payload} in the queue (inside the transaction of the change, so the job exists exactly when the
 * change does); the worker (bin/console queue:work, or QUEUE_DRIVER=sync) runs the handler later and repeats it with backoff when the
 * outside system is down. A handler must be idempotent: a job can be delivered more than once.
 */
class EventRelay
{
    public function __construct(private HookService $hooks, private QueueInterface $queue)
    {
    }

    /**
     * @param list<string> $topics event names (InventoryEvents::*, OrderEvents::*, AccountingEvents::*, PaymentEvents::*)
     * @param (callable(string, array<mixed>): bool)|null $filter return false to skip an event (a plugin that is switched off, loop protection)
     */
    public function subscribe(string $jobType, array $topics, ?callable $filter = null): void
    {
        foreach ($topics as $topic) {
            $this->hooks->add($topic, function (mixed ...$args) use ($jobType, $topic, $filter): void {
                $payload = self::payload($args);

                if ($filter !== null && $filter($topic, $payload) === false) {
                    return;
                }

                $this->queue->push($jobType, ['topic' => $topic, 'payload' => $payload]);
            });
        }
    }

    /**
     * What the hook passed, as a list that survives JSON: one array stays as it is; (int $orderId, 'a', 'b') becomes ['args' => [...]].
     *
     * @param list<mixed> $args
     * @return array<mixed>
     */
    private static function payload(array $args): array
    {
        if (count($args) === 1 && is_array($args[0])) {
            return $args[0];
        }

        return ['args' => $args];
    }
}
