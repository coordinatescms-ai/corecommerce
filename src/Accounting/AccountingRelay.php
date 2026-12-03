<?php

declare(strict_types=1);

namespace App\Accounting;

use App\Orders\OrderEvents;
use App\Payment\PaymentEvents;
use App\Support\Queue\JobHandlerInterface;
use App\Support\Queue\JobRegistry;
use App\Support\Queue\QueueInterface;
use CoreCommerce\Core\Hooks\HookService;

/**
 * Connects the events of the shop (order placed, status changed, money refunded) to the active accounting driver through the job queue.
 * With the driver "none" the listeners are not even registered. The job is put in the queue inside the transaction of the order,
 * so it exists exactly when the order change does; the worker calls AccountingProviderInterface::handle() later and repeats it when the system is down.
 */
final class AccountingRelay
{
    public static function register(AccountingDriverRegistry $registry, HookService $hooks, QueueInterface $queue, JobRegistry $jobs): void
    {
        $jobs->register(AccountingDriverRegistry::JOB, static fn (): JobHandlerInterface => new class ($registry) implements JobHandlerInterface {
            public function __construct(private AccountingDriverRegistry $registry)
            {
            }

            public function handle(array $payload): void
            {
                $this->registry->active()->handle(AccountingEvent::fromArray($payload));
            }
        });

        $push = static function (AccountingEvent $event) use ($registry, $queue): void {
            if ($registry->enabled()) {
                $queue->push(AccountingDriverRegistry::JOB, $event->toArray());
            }
        };

        $hooks->add(OrderEvents::PLACED, static function (int $orderId) use ($push): void {
            $push(new AccountingEvent(AccountingEvent::ORDER_PLACED, $orderId));
        });
        $hooks->add(OrderEvents::STATUS_CHANGED, static function (int $orderId, string $from, string $to) use ($push): void {
            $push(new AccountingEvent(AccountingEvent::ORDER_STATUS_CHANGED, $orderId, ['from' => $from, 'to' => $to]));
        });
        $hooks->add(PaymentEvents::REFUNDED, static function (array $refund) use ($push): void {
            $push(new AccountingEvent(AccountingEvent::REFUND, (int) $refund['order_id'], [
                'payment_id' => (int) $refund['payment_id'],
                'amount' => (string) $refund['amount'],
                'currency' => (string) $refund['currency'],
                'source' => (string) $refund['source'],
            ]));
        });
    }
}
