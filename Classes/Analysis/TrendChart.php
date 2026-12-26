<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/**
 * Heights of the stacked columns of a chart, computed on the server: the chart needs neither
 * scripts nor inline styles, and its width is left to the page.
 *
 * Touching segments are separated by a gap, and a column ends at its total on the axis: the
 * gaps are taken from the column, not added to it. Only a column too small for its segments
 * and their gaps ends higher.
 *
 * @internal
 *
 * @phpstan-type Segment array{series:string,y:int,height:int,end:bool}
 * @phpstan-type Chart array{height:int,maximum:int,columns:list<list<Segment>>}
 */
final class TrendChart
{
    public const SERIES_ALLOWED = 'allowed';
    public const SERIES_BLOCKED = 'blocked';
    public const SERIES_SENT    = 'sent';

    public const GAP         = 2;
    public const MIN_SEGMENT = 2;

    /**
     * @param list<TrendPoint>     $points
     * @param list<self::SERIES_*> $series the parts of a column, from the baseline upwards
     * @param int                  $height height of the plot in pixels
     *
     * @return Chart "y" is the distance of a segment from the top of the plot, "end" marks the upper end of its column
     */
    public static function build(array $points, array $series, int $height): array
    {
        $values  = array_map(static fn (TrendPoint $point): array => array_map(static fn (string $part): int => self::value($point, $part), $series), $points);
        $maximum = self::axisMaximum(max([0, ...array_map(array_sum(...), $values)]));

        return [
            'height'  => $height,
            'maximum' => $maximum,
            'columns' => array_map(static fn (array $parts): array => self::segments(array_combine($series, $parts), $maximum, $height), $values),
        ];
    }

    /** The smallest round axis maximum whose half is a whole number: 2, 4, 10, 20, 40, 50, 100 … */
    public static function axisMaximum(int $max): int
    {
        foreach ([2, 4] as $candidate) {
            if ($max <= $candidate) {
                return $candidate;
            }
        }
        for ($power = 10; $power <= 1_000_000_000_000_000; $power *= 10) {
            foreach ([1, 2, 4, 5] as $factor) {
                if ($max <= $factor * $power) {
                    return $factor * $power;
                }
            }
        }

        return $max + $max % 2;
    }

    private static function value(TrendPoint $point, string $series): int
    {
        return match ($series) {
            self::SERIES_BLOCKED => $point->blocked,
            self::SERIES_SENT    => $point->sentAnyway,
            default              => $point->allowed,
        };
    }

    /**
     * @param array<string,int> $parts series => decisions, from the baseline upwards
     *
     * @return list<Segment> segments of the series with at least one decision
     */
    private static function segments(array $parts, int $maximum, int $plot): array
    {
        $parts = array_filter($parts, static fn (int $value): bool => $value > 0);
        if ($parts === []) {
            return [];
        }
        $gaps = (count($parts) - 1) * self::GAP;
        // A value above zero stays visible, however small its share is: the column then ends higher than its total.
        $room     = max((int) round(array_sum($parts) * $plot / $maximum), count($parts) * self::MIN_SEGMENT + $gaps) - $gaps;
        $heights  = self::apportion(array_values($parts), $room);
        $segments = [];
        $y        = $plot;
        foreach (array_keys($parts) as $index => $series) {
            $y -= $heights[$index];
            $segments[] = ['series' => $series, 'y' => $y, 'height' => $heights[$index], 'end' => $index === count($parts) - 1];
            $y -= self::GAP;
        }

        return $segments;
    }

    /**
     * Splits the room of a column among its values by largest remainders (Hamilton). Every value gets
     * at least MIN_SEGMENT; a value whose share is smaller is set to that minimum and the rest of the
     * room is shared again among the others. The heights add up to the room exactly, a larger value is
     * never drawn lower than a smaller one and equal values differ by at most one unit.
     *
     * @param list<int> $values positive values
     *
     * @return list<int>
     */
    private static function apportion(array $values, int $room): array
    {
        $heights = array_fill(0, count($values), self::MIN_SEGMENT);
        $open    = array_keys($values);
        $share   = $room;
        $sum     = 0;
        // Each round sets at least one more value to the minimum or ends the search; the largest
        // value always keeps its share. There are therefore at most as many rounds as values.
        foreach ($values as $ignored) {
            $share = $room - self::MIN_SEGMENT * (count($values) - count($open));
            $sum   = 0;
            foreach ($open as $index) {
                $sum += $values[$index];
            }
            $kept = [];
            foreach ($open as $index) {
                if (self::MIN_SEGMENT * $sum <= $values[$index] * $share) {
                    $kept[] = $index;
                }
            }
            if ($kept === $open) {
                break;
            }
            $open = $kept;
        }
        $rest       = $share;
        $remainders = [];
        foreach ($open as $index) {
            $heights[$index] = intdiv($values[$index] * $share, $sum);
            $rest -= $heights[$index];
            $remainders[$index] = $values[$index] * $share % $sum;
        }
        // Equal remainders: the larger value first, then the lower segment.
        uksort($remainders, static fn (int $a, int $b): int => [$remainders[$b], $values[$b], $a] <=> [$remainders[$a], $values[$a], $b]);
        $spare = array_flip(array_slice(array_keys($remainders), 0, $rest));

        return array_map(static fn (int $index): int => $heights[$index] + (int) isset($spare[$index]), array_keys($values));
    }
}
