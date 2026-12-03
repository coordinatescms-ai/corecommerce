<?php

namespace App\Admin;

/**
 * Geometry of a simple SVG line chart (pure calculation, no output).
 */
class LineChart
{
    public const WIDTH = 760;
    public const HEIGHT = 230;
    private const MARGIN_LEFT = 78;
    private const MARGIN_RIGHT = 44;
    private const MARGIN_TOP = 14;
    private const MARGIN_BOTTOM = 36;
    private const TICKS = 5;

    /**
     * @param float[] $values one value per point (at least one)
     * @param float|null $scaleMax the axis is made for this maximum when it is bigger (charts that share one axis)
     * @return array{width: int, height: int, ticks: array, points: array, polyline: string, baseline: float, max: float}
     */
    public static function build(array $values, ?float $scaleMax = null): array
    {
        $values = array_values(array_map('floatval', $values));
        $count = max(1, count($values));
        $step = self::niceStep(max(max($values ?: [0.0]), $scaleMax ?? 0.0));
        $top = $step * self::TICKS;

        $plotWidth = self::WIDTH - self::MARGIN_LEFT - self::MARGIN_RIGHT;
        $plotHeight = self::HEIGHT - self::MARGIN_TOP - self::MARGIN_BOTTOM;
        $baseline = self::MARGIN_TOP + $plotHeight;

        $ticks = [];

        for ($i = 0; $i <= self::TICKS; $i++) {
            $ticks[] = [
                'value' => $step * $i,
                'y' => round($baseline - ($plotHeight * $i / self::TICKS), 1),
            ];
        }

        $points = [];

        foreach ($values as $index => $value) {
            $points[] = [
                'value' => $value,
                'x' => round(self::MARGIN_LEFT + ($count > 1 ? $plotWidth * $index / ($count - 1) : $plotWidth / 2), 1),
                'y' => round($baseline - ($top > 0 ? $plotHeight * $value / $top : 0), 1),
            ];
        }

        return [
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
            'left' => self::MARGIN_LEFT,
            'right' => self::WIDTH - self::MARGIN_RIGHT,
            'ticks' => $ticks,
            'points' => $points,
            'polyline' => implode(' ', array_map(fn ($p) => $p['x'] . ',' . $p['y'], $points)),
            'baseline' => $baseline,
            'max' => $top,
        ];
    }

    /**
     * Several lines on one axis (the period and the previous one).
     *
     * @param array<int,float[]> $series
     * @return array<int,array> one build() result per line; the axis (ticks) is the same in all
     */
    public static function buildMany(array $series): array
    {
        $max = 0.0;

        foreach ($series as $values) {
            $max = max($max, max(array_map('floatval', $values) ?: [0.0]));
        }

        return array_map(fn (array $values): array => self::build($values, $max), $series);
    }

    /**
     * Rounded step so that TICKS steps cover the maximum (1, 2, 5 x 10^n); 0.2 for an empty chart (axis 0..1).
     */
    private static function niceStep(float $max): float
    {
        if ($max <= 0) {
            return 0.2;
        }

        $raw = $max / self::TICKS;
        $magnitude = 10 ** floor(log10($raw));
        $normalized = $raw / $magnitude;

        $nice = match (true) {
            $normalized <= 1 => 1,
            $normalized <= 2 => 2,
            $normalized <= 5 => 5,
            default => 10,
        };

        return $nice * $magnitude;
    }
}
