<?php

namespace App\Delivery;

use App\Delivery\Dto\Quote;
use App\Delivery\Dto\QuoteRequest;
use App\Delivery\Exceptions\PermanentCarrierException;
use App\Delivery\Exceptions\TemporaryCarrierException;
use App\Support\Cache\CacheInterface;

/**
 * Delivery price for a method. The carrier's answer is cached (15 min) by everything that influences it,
 * so recalculating the cart or reloading the checkout never calls the API again.
 * If the carrier is down (or answers in another currency than the shop's) the method's flat price is used and
 * the quote is marked `estimated`: checkout keeps working.
 */
class QuoteService
{
    public const TTL = 900;
    public const FALLBACK_TTL = 60;

    public function __construct(private CarrierRegistry $carriers, private CacheInterface $cache)
    {
    }

    /**
     * @param array $method  a row of DeliveryMethodService
     * @throws PermanentCarrierException the carrier cannot deliver this (the buyer must pick another method)
     */
    public function quote(array $method, string $country, array $destination, int $declaredCents, int $weightGrams, string $currency, array $items = []): Quote
    {
        $carrier = $this->carriers->get($method['carrier']);
        $request = new QuoteRequest($country, $destination, $declaredCents, $weightGrams, $currency, (int) $method['price_cents'], $items);
        ksort($destination);
        $key = 'delivery.quote.' . sha1(json_encode([$method['carrier'], $method['price_cents'], $country, $destination, $declaredCents, $weightGrams, $currency, array_map(fn ($i) => $i->pricingKey(), $items)]));
        $hit = $this->cache->get($key);

        if (is_array($hit) && isset($hit['amount'], $hit['currency'])) {
            return Quote::fromArray($hit);
        }

        try {
            $quote = $carrier->quote($request);
        } catch (TemporaryCarrierException $e) {
            error_log("Quote of {$method['carrier']} failed, flat price used: " . $e->getMessage());

            return $this->fallback($key, $request);
        } catch (PermanentCarrierException $e) {
            // The carrier refused to price this parcel (a setting of the shop, an unknown city...). The buyer must not be stopped by it:
            // the flat price is used and shown as an estimate; the reason is in the log for the owner.
            error_log("Quote of {$method['carrier']} was refused, flat price used: " . $e->getMessage());

            return $this->fallback($key, $request);
        }

        if ($quote->currency !== $currency) {
            error_log("Quote of {$method['carrier']} is in {$quote->currency}, the shop works in {$currency}: flat price used.");

            return $this->fallback($key, $request);
        }

        $this->cache->set($key, $quote->toArray(), self::TTL);

        return $quote;
    }

    private function fallback(string $key, QuoteRequest $request): Quote
    {
        $quote = (new Quote($request->methodPriceCents, $request->currency))->asEstimated();
        $this->cache->set($key, $quote->toArray(), self::FALLBACK_TTL);

        return $quote;
    }
}
