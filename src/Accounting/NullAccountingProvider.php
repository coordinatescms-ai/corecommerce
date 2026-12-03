<?php

declare(strict_types=1);

namespace App\Accounting;

/** The default driver "none": the shop does not talk to a bookkeeping system. */
final class NullAccountingProvider implements AccountingProviderInterface
{
    public function driver(): string
    {
        return AccountingDriverRegistry::NONE;
    }

    public function capabilities(): array
    {
        return [];
    }

    public function handle(AccountingEvent $event): void
    {
    }
}
