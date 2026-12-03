<?php

namespace App\Payment;

use App\Payment\Dto\PaymentAction;
use App\Payment\Dto\PaymentNotification;
use App\Payment\Dto\PaymentRequest;
use App\Payment\Contracts\GatewaySettingField;
use App\Payment\Exceptions\IgnoredNotificationException;
use App\Payment\Exceptions\InvalidNotificationException;
use App\Payment\Exceptions\PaymentGatewayException;

/**
 * THE contract of a payment gateway (Strategy). The core only talks to this interface; a gateway knows the core only through
 * this file and the DTOs. Optional abilities are separate interfaces (RefundableInterface, StatusCheckInterface).
 *
 * The flow of an online payment:
 *   1. the buyer places the order (status awaiting_payment) -> the core calls initiate() and sends the buyer to the gateway;
 *   2. the gateway tells the shop the result (webhook) -> parseNotification() checks it is genuine, the core applies it;
 *   3. the buyer comes back to the shop; the page shows what the database says, never what the URL says.
 */
interface PaymentGatewayInterface
{
    /** Unique stable key stored in the database: [a-z0-9_], 2-40 characters. */
    public function code(): string;

    /** Translation key of the gateway's name (the plugin ships its own lang files). */
    public function labelKey(): string;

    /** false for the built-in "offline" gateway (cash on delivery, transfer): no redirect, no webhook, the order is simply new. */
    public function isOnline(): bool;

    /**
     * Settings the administrator fills in (keys, test mode); the core renders and stores them. Secrets are encrypted by the core.
     *
     * @return GatewaySettingField[]
     */
    public function settingsFields(): array;

    /** Can the gateway take a payment in this currency right now (configured, currency supported)? An unavailable gateway is not offered at checkout. */
    public function isAvailable(string $currency): bool;

    /** Origins ("https://www.example.com") the buyer's browser is sent to; the core allows them in the CSP "form-action" of the payment page. @return string[] */
    public function formOrigins(): array;

    /**
     * What the browser must do to pay: open an address or submit a form. A gateway that must first create a payment session on its server may call it here
     * (and return the id in PaymentAction::$externalId); nothing is stored by the core until this method returns.
     *
     * @throws PaymentGatewayException the request cannot be built (not configured, amount refused)
     */
    public function initiate(PaymentRequest $request): PaymentAction;

    /**
     * Checks that a notification really comes from the gateway (signature) and says what it reports.
     *
     * @param array<string,string> $post    the parsed form fields of the request
     * @param array<string,string> $headers lower-case header names
     *
     * @throws InvalidNotificationException wrong signature or a body that is not a notification: the core answers 400 and changes nothing
     * @throws IgnoredNotificationException a genuine notification about something else (another event type): the core answers 200 and changes nothing
     */
    public function parseNotification(string $rawBody, array $post, array $headers): PaymentNotification;
}
