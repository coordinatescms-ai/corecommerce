<?php

declare(strict_types=1);

namespace App\Integration;

/**
 * Takes calls of an outside system at  POST /integrations/webhook/{channel}.
 *
 * The core does no authentication for the channel: the receiver MUST check the signature itself (WebhookSignature) before it trusts the body,
 * and throw InvalidWebhookException when it is wrong. The receiver must be idempotent: the sender repeats a call it did not get an answer to.
 * What to do with the data is up to the plugin: InventorySyncService (stock levels), your own tables, the job queue.
 */
interface WebhookReceiverInterface
{
    /** The channel in the address: 2-40 characters a-z 0-9 _ - ("acme-wms"). */
    public function channel(): string;

    /** @throws InvalidWebhookException */
    public function handle(WebhookRequest $request): WebhookResponse;
}
