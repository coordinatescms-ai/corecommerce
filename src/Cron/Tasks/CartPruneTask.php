<?php

namespace App\Cron\Tasks;

use App\Cart\CartRepository;
use App\Cron\CronTaskInterface;

/** Deletes saved carts nobody touched for a long time: the work of `cart:prune`. */
final class CartPruneTask implements CronTaskInterface
{
    /** @param \Closure():CartRepository $carts */
    public function __construct(private \Closure $carts)
    {
    }

    public function code(): string
    {
        return 'cart_prune';
    }
    public function titleKey(): string
    {
        return 'cron_task_cart_prune';
    }
    public function descriptionKey(): string
    {
        return 'cron_task_cart_prune_desc';
    }
    public function defaultSchedule(): string
    {
        return '30 3 * * *';
    }
    public function defaultTimeout(): int
    {
        return 300;
    }
    public function script(): string
    {
        return 'scripts/cron/cart_prune.php';
    }

    public function run(array $options = []): string
    {
        return sprintf('carts deleted: %d', ($this->carts)()->prune(max(1, min((int) ($options['days'] ?? 90), 3650))));
    }
}
