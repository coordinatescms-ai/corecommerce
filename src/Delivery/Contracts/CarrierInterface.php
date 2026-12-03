<?php

namespace App\Delivery\Contracts;

use App\Delivery\Dto\Quote;
use App\Delivery\Exceptions\PermanentCarrierException;
use App\Delivery\Exceptions\TemporaryCarrierException;
use App\Delivery\Dto\QuoteRequest;
use App\Delivery\Dto\ShipmentRequest;
use App\Delivery\Dto\ShipmentResult;

/**
 * THE contract of a delivery service (Strategy). Every carrier (Nova Poshta, Ukrposhta, DHL, Meest, a courier,
 * a pickup point) implements it; the core only ever talks to this interface (Dependency Inversion).
 * The core knows nothing about carriers; carriers know the core only through this file and the DTOs.
 */
interface CarrierInterface
{
    /** Unique stable key, stored in the database: [a-z0-9_], 2-40 characters (for example "nova_poshta"). */
    public function code(): string;

    /** Translation key of the carrier's name (the plugin ships its own lang files). */
    public function labelKey(): string;

    /** ISO 3166-1 alpha-2 countries the carrier delivers to; [] = any country. */
    public function countries(): array;

    /**
     * Settings the administrator fills in (API key, sender data); the core renders and stores them.
     *
     * @return SettingField[]
     */
    public function settingsFields(): array;

    /**
     * What the buyer must give for this carrier (the "polymorphic" part: a Nova Poshta city + warehouse,
     * a postal index, an address to the door). The checkout renders it and the core stores it as JSON.
     *
     * @return DestinationField[]
     */
    public function destinationFields(): array;

    /**
     * Checks and cleans the buyer's input. Never trust the browser: unknown keys must be dropped.
     *
     * @return array{data: array<string,string>, errors: array<string,string>} errors: field => translation key
     */
    public function normalizeDestination(array $input): array;

    /**
     * Price of the delivery. May call the carrier's API (the core caches the answer).
     *
     * @throws TemporaryCarrierException the service is unreachable right now
     * @throws PermanentCarrierException the request itself is not acceptable
     */
    public function quote(QuoteRequest $request): Quote;

    /** false for carriers without waybills (pickup, flat-rate courier): the core then skips the queue. */
    public function createsShipments(): bool;

    /**
     * Creates the waybill at the carrier. Runs in a background job: it is retried while it throws
     * TemporaryCarrierException. It must be idempotent: when $request->reference was already used, return the same waybill.
     *
     * @throws TemporaryCarrierException retry later
     * @throws PermanentCarrierException do not retry (invalid data, rejected by the carrier)
     */
    public function createShipment(ShipmentRequest $request): ShipmentResult;
}
