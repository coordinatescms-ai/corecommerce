<?php

declare(strict_types=1);

namespace App\Feed;

/** Counts what a feed build left out and why, and keeps a few examples for the report (Hotline and Google Merchant). */
final class SkipCollector
{
    private const SAMPLE = 15;
    /** Reasons that are normal (the shop owner switched it off): counted, but not shown as examples. */
    private const QUIET = ['category_off', 'no_stock'];

    /** @var array<string,int> */
    private array $reasons = [];
    /** @var array<string,int> */
    private array $warnings = [];
    /** @var list<array{product_id:mixed,external_id:mixed,reason:string}> */
    private array $sample = [];
    private int $skipped = 0;

    /** @param array{skipped:array<int,array{reason:string,product_id:mixed,external_id:mixed}>,warnings:array<string,int>} $result what ItemBuilder::build() returned */
    public function add(array $result): void
    {
        foreach ($result['skipped'] as $skip) {
            $this->skipped++;
            $this->reasons[$skip['reason']] = ($this->reasons[$skip['reason']] ?? 0) + 1;

            if (count($this->sample) < self::SAMPLE && !in_array($skip['reason'], self::QUIET, true)) {
                $this->sample[] = ['product_id' => $skip['product_id'], 'external_id' => $skip['external_id'], 'reason' => $skip['reason']];
            }
        }

        foreach ($result['warnings'] as $code => $count) {
            $this->warnings[$code] = ($this->warnings[$code] ?? 0) + $count;
        }
    }

    public function skipped(): int
    {
        return $this->skipped;
    }

    /** @return array<string,int> */
    public function reasons(): array
    {
        return $this->reasons;
    }

    /** @return array<string,int> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** @return list<array{product_id:mixed,external_id:mixed,reason:string}> */
    public function sample(): array
    {
        return $this->sample;
    }
}
