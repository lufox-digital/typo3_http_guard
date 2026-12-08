<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/**
 * Geometry of the stacked trend columns, computed on the server so that the chart needs
 * neither scripts nor inline styles. All coordinates are whole SVG user units.
 *
 * One column per hour or day. Allowed decisions stand on the baseline, blocked ones follow,
 * decisions that were not blocked are on top. Touching segments are separated by a gap and
 * only the upper end of a column is rounded. The top of a column stands at its total on the
 * axis: the gaps are taken from the column, not added to it. Only a column too small for its
 * segments and their gaps stands higher.
 *
 * @phpstan-type Segment array{series:string,x:int,y:int,width:int,height:int,path:string}
 * @phpstan-type Bar array{slot:int,x:int,center:int,label:string,showLabel:bool,start:int,total:int,allowed:int,blocked:int,notBlocked:int,segments:list<Segment>,coverage:string,until:int}
 * @phpstan-type Tick array{value:int,y:int}
 * @phpstan-type Chart array{width:int,height:int,left:int,right:int,top:int,baseline:int,labelY:int,max:int,ticks:list<Tick>,bars:list<Bar>}
 */
final class TrendChart
{
    public const SERIES_ALLOWED     = 'allowed';
    public const SERIES_BLOCKED     = 'blocked';
    public const SERIES_NOT_BLOCKED = 'not-blocked';

    public const PLOT_HEIGHT = 120;
    public const SLOT        = 24;
    public const BAR         = 16;
    public const GAP         = 2;
    public const RADIUS      = 4;
    public const LEFT        = 48;
    public const TOP         = 8;
    public const AXIS_BAND   = 22;
    public const MIN_SEGMENT = 2;
    private const MAX_LABELS = 12;

    /**
     * @param list<TrendPoint> $points
     *
     * @return Chart
     */
    public static function build(array $points): array
    {
        $max = 0;
        foreach ($points as $point) {
            $max = max($max, $point->total());
        }
        $scale    = self::axisMaximum($max);
        $baseline = self::TOP + self::PLOT_HEIGHT;
        // A label is wider than one column: at most every second column is labelled.
        $every = max(2, (int) ceil(count($points) / self::MAX_LABELS));
        $bars  = [];
        foreach ($points as $index => $point) {
            $slot   = self::LEFT + $index * self::SLOT;
            $x      = $slot + intdiv(self::SLOT - self::BAR, 2);
            $bars[] = [
                'slot'       => $slot,
                'x'          => $x,
                'center'     => $slot + intdiv(self::SLOT, 2),
                'label'      => $point->label,
                'showLabel'  => $index % $every === 0,
                'start'      => $point->start,
                'total'      => $point->total(),
                'allowed'    => $point->allowed,
                'blocked'    => $point->blocked,
                'notBlocked' => $point->notBlocked,
                'segments'   => self::segments($point, $scale, $x, $baseline),
                'coverage'   => $point->coverage,
                'until'      => $point->until,
            ];
        }
        $ticks = [];
        foreach ([0, intdiv($scale, 2), $scale] as $value) {
            $ticks[] = ['value' => $value, 'y' => $baseline - intdiv($value * self::PLOT_HEIGHT, $scale)];
        }

        return [
            'width'    => self::LEFT + max(1, count($points)) * self::SLOT,
            'height'   => $baseline + self::AXIS_BAND,
            'left'     => self::LEFT,
            'right'    => self::LEFT + max(1, count($points)) * self::SLOT,
            'top'      => self::TOP,
            'baseline' => $baseline,
            'labelY'   => $baseline + 15,
            'max'      => $scale,
            'ticks'    => $ticks,
            'bars'     => $bars,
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

    /** @return list<Segment> non-empty segments from the baseline upwards */
    private static function segments(TrendPoint $point, int $scale, int $x, int $baseline): array
    {
        $stack = [];
        foreach ([[self::SERIES_ALLOWED, $point->allowed], [self::SERIES_BLOCKED, $point->blocked], [self::SERIES_NOT_BLOCKED, $point->notBlocked]] as [$series, $value]) {
            if ($value > 0) {
                $stack[] = [$series, $value];
            }
        }
        if ($stack === []) {
            return [];
        }
        $total = $point->total();
        $gaps  = (count($stack) - 1) * self::GAP;
        // A value above zero stays visible, however small its share is: the column then stands higher than its total.
        $room     = max((int) round($total * self::PLOT_HEIGHT / $scale), count($stack) * self::MIN_SEGMENT + $gaps) - $gaps;
        $heights  = self::apportion(array_column($stack, 1), $room);
        $segments = [];
        $y        = $baseline;
        $last     = count($stack) - 1;
        foreach ($stack as $index => [$series]) {
            $height = $heights[$index];
            $y -= $height;
            $segments[] = [
                'series' => $series,
                'x'      => $x,
                'y'      => $y,
                'width'  => self::BAR,
                'height' => $height,
                'path'   => $index === $last ? self::roundedTop($x, $y, self::BAR, $height) : '',
            ];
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

    /** Outline of a column end: rounded at the top, square towards the baseline. */
    private static function roundedTop(int $x, int $y, int $width, int $height): string
    {
        $radius = min(self::RADIUS, $height, intdiv($width, 2));
        $right  = $x + $width;
        $bottom = $y + $height;

        return sprintf(
            'M%d,%d V%d Q%d,%d %d,%d H%d Q%d,%d %d,%d V%d Z',
            $x,
            $bottom,
            $y + $radius,
            $x,
            $y,
            $x + $radius,
            $y,
            $right - $radius,
            $right,
            $y,
            $right,
            $y + $radius,
            $bottom,
        );
    }
}
