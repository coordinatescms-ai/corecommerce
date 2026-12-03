<?php

declare(strict_types=1);

namespace App\Accounting;

/**
 * The contract of an accounting plugin (a bookkeeping program, a fiscal / tax-reporting service of a market).
 *
 * The core does NOT decide what an invoice is, when it is issued or how it is numbered: that differs from country to country. The core
 * only (1) tells the active provider what happened, as AccountingEvent, through the job queue and (2) can build a neutral copy of
 * an order as AccountingDocument (AccountingDocumentFactory). The provider chooses what to do: issue an invoice on payment, a receipt on
 * shipment, a credit note on a refund, or ignore the event.
 *
 * Switch: ACCOUNTING_DRIVER=code (config 'accounting.driver'); the default "none" does nothing and costs nothing.
 */
interface AccountingProviderInterface
{
    public const CAP_INVOICE = 'invoice';
    public const CAP_CREDIT_NOTE = 'credit_note';
    public const CAP_RECEIPT = 'receipt';

    /** The code of the driver, as written in the configuration ("acme-books"). */
    public function driver(): string;

    /** @return list<string> the CAP_* constants the driver supports. */
    public function capabilities(): array;

    /**
     * Handles one event. Runs in the queue worker: throw any exception to be retried later with backoff. MUST be idempotent:
     * the same event can be delivered more than once (check whether the document of this order already exists in the accounting system).
     */
    public function handle(AccountingEvent $event): void;
}
