<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\NrHttpGuard\Analysis\TrendChart;
use Netresearch\NrHttpGuard\Analysis\TrendPoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrendChartTest extends TestCase
{
    public function testColumnsAreStackedFromTheBaselineWithGapsAndARoundedUpperEnd(): void
    {
        $chart = TrendChart::build(
            [
                new TrendPoint(100, '10:00', 50, 30, 20),
                new TrendPoint(200, '11:00', 0, 0, 0),
                new TrendPoint(300, '12:00', 40, 0, 0),
            ],
        );
        self::assertSame(
            [120, 150, 48, 120, 8, 128, 143, 100],
            [$chart['width'], $chart['height'], $chart['left'], $chart['right'], $chart['top'], $chart['baseline'], $chart['labelY'], $chart['max']],
        );
        self::assertSame([['value' => 0, 'y' => 128], ['value' => 50, 'y' => 68], ['value' => 100, 'y' => 8]], $chart['ticks']);

        $first = $chart['bars'][0];
        self::assertSame([48, 52, 60, '10:00', true, 100, 100], [$first['slot'], $first['x'], $first['center'], $first['label'], $first['showLabel'], $first['start'], $first['total']]);
        // 116 units carry the values, the rest is the two gaps of a full stack.
        self::assertSame(
            [
                ['series' => 'allowed', 'x' => 52, 'y' => 70, 'width' => 16, 'height' => 58, 'path' => ''],
                ['series' => 'blocked', 'x' => 52, 'y' => 33, 'width' => 16, 'height' => 35, 'path' => ''],
                ['series' => 'not-blocked', 'x' => 52, 'y' => 8, 'width' => 16, 'height' => 23, 'path' => 'M52,31 V12 Q52,8 56,8 H64 Q68,8 68,12 V31 Z'],
            ],
            $first['segments'],
        );
        self::assertSame([], $chart['bars'][1]['segments']);
        // A single series is its own upper end.
        self::assertSame(
            [['series' => 'allowed', 'x' => 100, 'y' => 80, 'width' => 16, 'height' => 48, 'path' => 'M100,128 V84 Q100,80 104,80 H112 Q116,80 116,84 V128 Z']],
            $chart['bars'][2]['segments'],
        );
    }

    public function testTheTopOfAColumnMeetsTheAxisAtItsTotalWhateverTheNumberOfSegments(): void
    {
        $chart = TrendChart::build(
            [
                new TrendPoint(1, 'a', 50, 0, 0),
                new TrendPoint(2, 'b', 17, 17, 16),
                new TrendPoint(3, 'c', 48, 1, 1),
                new TrendPoint(4, 'd', 100, 0, 0),
                new TrendPoint(5, 'e', 99, 1, 0),
                new TrendPoint(6, 'f', 98, 1, 1),
                new TrendPoint(7, 'g', 20, 20, 10),
            ],
        );
        self::assertSame(100, $chart['max']);
        $ticks = array_column($chart['ticks'], 'y', 'value');
        foreach ($chart['bars'] as $bar) {
            // The gaps between the segments are part of the column, not added on top of it.
            self::assertSame($ticks[$bar['total']], min(array_column($bar['segments'], 'y')), $bar['label']);
        }
        self::assertSame([19, 19, 18], array_column($chart['bars'][1]['segments'], 'height'));
        self::assertSame([52, 2, 2], array_column($chart['bars'][2]['segments'], 'height'));
    }

    public function testAColumnIsAsHighAsItsShareOfTheAxisRoundedToTheNearestUnit(): void
    {
        // 120 units stand for 1000 decisions: 997 decisions are 119.64 units, 26 are 3.12 units.
        $chart = TrendChart::build([new TrendPoint(1, 'a', 997, 0, 0), new TrendPoint(2, 'b', 26, 0, 0)]);
        self::assertSame(1000, $chart['max']);
        self::assertSame([[120], [3]], [array_column($chart['bars'][0]['segments'], 'height'), array_column($chart['bars'][1]['segments'], 'height')]);
    }

    public function testATinyColumnIsLiftedOnlyAsFarAsItsSegmentsNeed(): void
    {
        $chart = TrendChart::build([new TrendPoint(1, 'a', 997, 0, 0), new TrendPoint(2, 'b', 1, 1, 1), new TrendPoint(3, 'c', 0, 0, 2)]);
        self::assertSame(1000, $chart['max']);
        // Three visible segments and their two gaps need ten units, far more than three decisions.
        self::assertSame([2, 2, 2], array_column($chart['bars'][1]['segments'], 'height'));
        self::assertSame(118, min(array_column($chart['bars'][1]['segments'], 'y')));
        self::assertSame([['series' => 'not-blocked', 'x' => 52 + 2 * TrendChart::SLOT, 'y' => 126, 'width' => 16, 'height' => 2, 'path' => 'M100,128 V128 Q100,126 102,126 H114 Q116,126 116,128 V128 Z']], $chart['bars'][2]['segments']);
    }

    public function testASmallShareStaysVisibleAndTheStackNeverLeavesThePlot(): void
    {
        $chart = TrendChart::build([new TrendPoint(1, 'a', 998, 1, 1), new TrendPoint(2, 'b', 1, 0, 999)]);
        self::assertSame(1000, $chart['max']);
        foreach ($chart['bars'] as $bar) {
            $top = $chart['baseline'];
            foreach ($bar['segments'] as $segment) {
                self::assertGreaterThanOrEqual(TrendChart::MIN_SEGMENT, $segment['height']);
                self::assertSame($top - $segment['height'], $segment['y'], 'segments follow each other separated by the gap');
                $top = $segment['y'] - TrendChart::GAP;
                self::assertGreaterThanOrEqual($chart['top'], $segment['y']);
                self::assertLessThanOrEqual($chart['baseline'], $segment['y'] + $segment['height']);
            }
        }
        self::assertSame([112, 2, 2], array_column($chart['bars'][0]['segments'], 'height'));
        self::assertSame(['allowed', 'not-blocked'], array_column($chart['bars'][1]['segments'], 'series'));
        // A two-unit segment is rounded with a two-unit radius.
        self::assertSame('M28,10 V10 Q28,8 30,8 H42 Q44,8 44,10 V10 Z', str_replace(['M52', '52,', ' 54,', 'H66', 'Q68,', ' 68,'], ['M28', '28,', ' 30,', 'H42', 'Q44,', ' 44,'], $chart['bars'][0]['segments'][2]['path']));
    }

    /**
     * @return iterable<string, array{int, array{int, int, int}, list<int>, int}>
     */
    public static function apportionedColumns(): iterable
    {
        // 201 decisions on an axis of 400 are 60 units; two gaps leave 56. The two units of the smallest
        // value leave 54 for 100 and 99 (27.14 and 26.86): the larger remainder goes to 99.
        yield 'a smaller value never stands higher' => [400, [100, 99, 2], [27, 27, 2], 68];
        yield 'equal values: the lower segment takes the spare unit first' => [4, [1, 1, 1], [29, 29, 28], 38];
        yield 'equal values that share the spare units equally' => [100, [30, 40, 30], [35, 46, 35], 8];
        yield 'equal values without a spare unit' => [100, [33, 33, 34], [38, 38, 40], 8];
        yield 'equal values apart from each other' => [4, [2, 0, 2], [59, 59], 8];
        // Six units: after the minimum for 1, the share of 3 (1.6 units) is below the minimum as well.
        yield 'the minimum is applied again to what is left' => [1000, [1, 3, 5], [2, 2, 2], 118];
    }

    /**
     * @param array{int, int, int} $values
     * @param list<int>            $heights
     */
    #[DataProvider('apportionedColumns')]
    public function testSegmentsAreApportionedByLargestRemainders(int $axis, array $values, array $heights, int $top): void
    {
        $chart = TrendChart::build([new TrendPoint(1, 'a', ...$values), new TrendPoint(2, 'b', $axis, 0, 0)]);
        self::assertSame($axis, $chart['max']);
        self::assertSame($heights, array_column($chart['bars'][0]['segments'], 'height'));
        self::assertSame($top, min(array_column($chart['bars'][0]['segments'], 'y')));
    }

    public function testSegmentHeightsFollowTheirValuesAndFillTheColumnExactly(): void
    {
        $samples = [0, 1, 2, 3, 5, 8, 13, 21, 50, 99, 100, 133, 200, 333];
        foreach ([10, 40, 100, 400, 1000] as $axis) {
            $points = [new TrendPoint(0, 'axis', $axis, 0, 0)];
            foreach ($samples as $allowed) {
                foreach ($samples as $blocked) {
                    foreach ($samples as $notBlocked) {
                        if ($allowed + $blocked + $notBlocked <= $axis) {
                            $points[] = new TrendPoint(count($points), 'p', $allowed, $blocked, $notBlocked);
                        }
                    }
                }
            }
            $chart = TrendChart::build($points);
            self::assertSame($axis, $chart['max']);
            foreach ($chart['bars'] as $bar) {
                $values   = array_values(array_filter([$bar['allowed'], $bar['blocked'], $bar['notBlocked']], static fn (int $value): bool => $value > 0));
                $heights  = array_column($bar['segments'], 'height');
                $context  = sprintf('axis %d, values %s, heights %s', $axis, implode('/', $values), implode('/', $heights));
                $gaps     = (count($values) - 1) * TrendChart::GAP;
                $expected = $values === [] ? 0 : max((int) round($bar['total'] * TrendChart::PLOT_HEIGHT / $axis), count($values) * TrendChart::MIN_SEGMENT + $gaps);
                self::assertSame($expected, $values === [] ? 0 : array_sum($heights) + $gaps, $context);
                foreach ($values as $i => $value) {
                    self::assertGreaterThanOrEqual(TrendChart::MIN_SEGMENT, $heights[$i], $context);
                    foreach ($values as $j => $other) {
                        if ($value < $other) {
                            self::assertLessThanOrEqual($heights[$j], $heights[$i], $context);
                        } elseif ($value === $other) {
                            self::assertLessThanOrEqual(1, abs($heights[$i] - $heights[$j]), $context);
                        }
                    }
                }
            }
        }
    }

    public function testTheAxisEndsAtARoundValueWithAWholeNumberInTheMiddle(): void
    {
        $expected = [0 => 2, 1 => 2, 2 => 2, 3 => 4, 4 => 4, 5 => 10, 10 => 10, 11 => 20, 21 => 40, 41 => 50, 51 => 100, 101 => 200, 399 => 400, 401 => 500, 501 => 1000, 12345 => 20000, 999999 => 1000000];
        foreach ($expected as $max => $axis) {
            self::assertSame($axis, TrendChart::axisMaximum($max), (string) $max);
            self::assertSame(0, $axis % 2);
            self::assertGreaterThanOrEqual($max, $axis);
        }
        self::assertSame(PHP_INT_MAX - 1 + 2, TrendChart::axisMaximum(PHP_INT_MAX - 1) + 2 - (PHP_INT_MAX - 1) % 2);
    }

    public function testAxisLabelsAreThinnedOutForLongPeriods(): void
    {
        $points = [];
        for ($index = 0; $index < 31; ++$index) {
            $points[] = new TrendPoint($index, (string) $index, $index, 0, 0);
        }
        $chart = TrendChart::build($points);
        self::assertSame([0, 3, 6, 9, 12, 15, 18, 21, 24, 27, 30], array_keys(array_filter(array_column($chart['bars'], 'showLabel'))));
        self::assertSame(TrendChart::LEFT + 31 * TrendChart::SLOT, $chart['width']);
        self::assertCount(12, array_filter(array_column(TrendChart::build(array_slice($points, 0, 24))['bars'], 'showLabel')));
        // 25 columns need every third label (25 / 12 rounded up), a short trend every second one.
        self::assertSame([0, 3, 6, 9, 12, 15, 18, 21, 24], array_keys(array_filter(array_column(TrendChart::build(array_slice($points, 0, 25))['bars'], 'showLabel'))));
        self::assertSame([0, 2, 4], array_keys(array_filter(array_column(TrendChart::build(array_slice($points, 0, 5))['bars'], 'showLabel'))));
    }

    public function testAnEmptyTrendStillHasAValidDrawingArea(): void
    {
        $chart = TrendChart::build([]);
        self::assertSame([TrendChart::LEFT + TrendChart::SLOT, TrendChart::LEFT + TrendChart::SLOT, 150, 2, []], [$chart['width'], $chart['right'], $chart['height'], $chart['max'], $chart['bars']]);
        self::assertSame(TrendChart::LEFT + TrendChart::SLOT, TrendChart::build([new TrendPoint(1, 'a', 1, 0, 0)])['right']);
        self::assertSame([0, 1, 2], array_column($chart['ticks'], 'value'));
        self::assertSame([], TrendChart::build([new TrendPoint(1, 'a', 0, 0, 0)])['bars'][0]['segments']);
    }
}
