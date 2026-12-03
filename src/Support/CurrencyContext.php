<?php

namespace App\Support;

use App\Services\CurrencyService;

/** The shop currency for the templates (Twig global `currency`). Lazy: the database is read on first use. */
class CurrencyContext
{
    public function __construct(private CurrencyService $currencies)
    {
    }

    public function getCode(): string
    {
        return $this->currencies->current()->code;
    }

    public function getSymbol(): string
    {
        return $this->currencies->current()->symbol;
    }

    /** An amount in the shop currency, or in the currency $code (an order keeps the currency it was placed in). */
    public function format(string|int|float $amount, ?string $code = null): string
    {
        $format = $code !== null && $code !== '' ? ($this->currencies->find($code) ?? $this->currencies->current()) : $this->currencies->current();

        return $format->format($amount);
    }

    /** JSON for the page script (format of a price). */
    public function getJson(): string
    {
        return (string) json_encode($this->currencies->current()->toArray(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
}
