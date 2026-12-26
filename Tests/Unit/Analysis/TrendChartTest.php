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
    private const ALL        = [TrendChart::SERIES_ALLOWED, TrendChart::SERIES_BLOCKED, TrendChart::SERIES_SENT];
    private const VIOLATIONS = [TrendChart::SERIES_BLOCKED, TrendChart::SERIES_SENT];

    public function testColumnsAreStackedFromTheBaselineWithGapsAndAMarkedUpperEnd(): void
    {
        $chart = TrendChart::build([self::point(60, 30, 10), self::point(0, 0, 0), self::point(0, 20, 0)], self::ALL, 100);
        self::assertSame(100, $chart['height']);
        self::assertSame(100, $chart['maximum']);
        self::assertSame(
            [
                [
                    ['series' => 'allowed', 'y' => 42, 'height' => 58, 'end' => false],
                    ['series' => 'blocked', 'y' => 11, 'height' => 29, 'end' => false],
                    ['series' => 'sent', 'y' => 0, 'height' => 9, 'end' => true],
                ],
                [],
                [['series' => 'blocked', 'y' => 80, 'height' => 20, 'end' => true]],
            ],
            $chart['columns'],
        );
    }

    public function testAChartShowsOnlyItsOwnSeriesAndScalesToThem(): void
    {
        $points     = [self::point(9000, 3, 1), self::point(8000, 0, 2)];
        $violations = TrendChart::build($points, self::VIOLATIONS, 120);
        self::assertSame(4, $violations['maximum']);
        self::assertSame([['blocked', 'sent'], ['sent']], array_map(static fn (array $column): array => array_column($column, 'series'), $violations['columns']));
        $allowed = TrendChart::build($points, [TrendChart::SERIES_ALLOWED], 120);
        self::assertSame(10000, $allowed['maximum']);
        self::assertSame([[['series' => 'allowed', 'y' => 12, 'height' => 108, 'end' => true]], [['series' => 'allowed', 'y' => 24, 'height' => 96, 'end' => true]]], $allowed['columns']);
    }

    public function testATinyValueStaysVisible(): void
    {
        $columns = TrendChart::build([self::point(0, 1000, 0), self::point(0, 1, 0), self::point(0, 1, 1)], self::VIOLATIONS, 120)['columns'];
        self::assertSame([['series' => 'blocked', 'y' => 118, 'height' => 2, 'end' => true]], $columns[1]);
        // Two values need two segments and the gap between them.
        self::assertSame([[118, 2, false], [114, 2, true]], array_map(static fn (array $segment): array => [$segment['y'], $segment['height'], $segment['end']], $columns[2]));
    }

    /**
     * @param list<int> $values  allowed, blocked, sent anyway
     * @param list<int> $heights
     */
    #[DataProvider('apportioned')]
    public function testSegmentsShareTheirColumnByLargestRemainders(int $axis, array $values, array $heights): void
    {
        // The first point only sets the axis.
        $chart = TrendChart::build([self::point($axis, 0, 0), self::point(...$values)], self::ALL, 120);
        self::assertSame($axis, $chart['maximum']);
        self::assertSame($heights, array_column($chart['columns'][1], 'height'));
    }

    /** @return iterable<string,array{int,list<int>,list<int>}> */
    public static function apportioned(): iterable
    {
        yield 'shares without a remainder' => [100, [50, 25, 25], [58, 29, 29]];

        yield 'a value whose share is too small gets the minimum' => [400, [100, 99, 2], [27, 27, 2]];

        yield 'equal values: the lower segment takes the spare unit first' => [4, [1, 1, 1], [29, 29, 28]];

        yield 'equal values without a spare unit' => [100, [33, 33, 34], [38, 38, 40]];

        yield 'equal values apart from each other' => [4, [2, 0, 2], [59, 59]];

        yield 'the minimum is applied again to what is left' => [1000, [1, 3, 5], [2, 2, 2]];
    }

    public function testEveryColumnEndsAtItsTotalAndKeepsTheOrderOfItsValues(): void
    {
        $plot = 120;
        foreach ([[1, 1, 1], [7, 2, 1], [1, 999, 0], [500, 1, 499], [3, 3, 994], [250, 250, 500], [123, 456, 321]] as $values) {
            foreach ([array_sum($values), 1000, 5000] as $axis) {
                $chart   = TrendChart::build([self::point($axis, 0, 0), self::point(...$values)], self::ALL, $plot);
                $message = implode('/', $values) . ' of ' . $chart['maximum'];
                $parts   = array_values(array_filter($values, static fn (int $value): bool => $value > 0));
                $column  = $chart['columns'][1];
                self::assertCount(count($parts), $column, $message);
                $gaps  = (count($parts) - 1) * TrendChart::GAP;
                $total = max((int) round(array_sum($parts) * $plot / $chart['maximum']), count($parts) * TrendChart::MIN_SEGMENT + $gaps);
                self::assertSame($plot - $total, $column[count($parts) - 1]['y'], $message);
                self::assertSame($plot, $column[0]['y'] + $column[0]['height'], $message);
                self::assertSame($total, array_sum(array_column($column, 'height')) + $gaps, $message);
                foreach ($column as $index => $segment) {
                    self::assertGreaterThanOrEqual(TrendChart::MIN_SEGMENT, $segment['height'], $message);
                    self::assertSame($index === count($parts) - 1, $segment['end'], $message);
                    if ($index > 0) {
                        self::assertSame($column[$index - 1]['y'] - TrendChart::GAP, $segment['y'] + $segment['height'], $message);
                    }
                    foreach ($column as $other => $compared) {
                        if ($parts[$index] > $parts[$other]) {
                            self::assertGreaterThanOrEqual($compared['height'], $segment['height'], $message);
                        }
                    }
                }
            }
        }
    }

    public function testTheAxisEndsAtARoundValueWithAWholeNumberInTheMiddle(): void
    {
        $expected = [0 => 2, 1 => 2, 2 => 2, 3 => 4, 4 => 4, 5 => 10, 10 => 10, 11 => 20, 20 => 20, 21 => 40, 40 => 40, 41 => 50, 50 => 50, 51 => 100, 101 => 200, 999 => 1000, 1001 => 2000, 48_523 => 50_000];
        foreach ($expected as $value => $maximum) {
            self::assertSame($maximum, TrendChart::axisMaximum($value), (string) $value);
        }
        self::assertSame(5_000_000_000_000_000, TrendChart::axisMaximum(4_000_000_000_000_001));
        self::assertSame(6_000_000_000_000_002, TrendChart::axisMaximum(6_000_000_000_000_001));
        self::assertSame(6_000_000_000_000_002, TrendChart::axisMaximum(6_000_000_000_000_002));
    }

    public function testATrendWithoutDecisionsHasAnAxisAndEmptyColumns(): void
    {
        self::assertSame(['height' => 120, 'maximum' => 2, 'columns' => [[], []]], TrendChart::build([self::point(0, 0, 0), self::point(5, 0, 0)], self::VIOLATIONS, 120));
        self::assertSame(['height' => 120, 'maximum' => 2, 'columns' => []], TrendChart::build([], self::VIOLATIONS, 120));
    }

    public function testAPointAddsUpItsDecisions(): void
    {
        $point = self::point(5, 3, 2);
        self::assertSame([5, 10, 'full'], [$point->violations(), $point->total(), $point->coverage]);
    }

    private static function point(int $allowed, int $blocked, int $sent): TrendPoint
    {
        return new TrendPoint(0, 3600, $allowed, $blocked, $sent);
    }
}
