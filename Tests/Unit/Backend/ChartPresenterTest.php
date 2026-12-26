<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\TrendPoint;
use Netresearch\NrHttpGuard\Backend\View\ChartPresenter;
use Netresearch\NrHttpGuard\Backend\View\Tables;
use Netresearch\NrHttpGuard\Backend\View\Wording;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\ModuleData;
use Netresearch\NrHttpGuard\Tests\Fixtures\RouteLinks;
use PHPUnit\Framework\TestCase;

final class ChartPresenterTest extends TestCase
{
    public function testTilesShowTheirShareOfAllDecisions(): void
    {
        $tiles = static fn (array $figures): array => array_map(
            static fn (array $tile): array => [$tile['series'], $tile['label'], $tile['value'], $tile['detail']],
            self::presenter()->tiles(ModuleData::totals(['24h' => $figures])['24h']),
        );
        self::assertSame(
            [
                ['', '[tile.total]', '#8', '[tile.total.detail]'],
                ['allowed', '[tile.allowed]', '#4', '[share.exact|%50]'],
                ['blocked', '[tile.blocked]', '#1', '[share.exact|%12.5]'],
                ['sent', '[tile.sent]', '#3', '[share.exact|%37.5]'],
            ],
            $tiles(['allowed' => 4, 'blocked' => 1, 'wouldDeny' => 2, 'unverifiable' => 1, 'total' => 8]),
        );
        // Without a decision there is no share, not a share of zero.
        self::assertSame(['[tile.total.detail]', '', '', ''], array_column($tiles([]), 3));
        // Rounding must not hide the one blocked request, nor claim that everything was allowed.
        self::assertSame(['[share.more|%99.9]', '[share.less|%0.1]', '[share.exact|%0]'], array_slice(array_column($tiles(['allowed' => 9999, 'blocked' => 1, 'total' => 10000]), 3), 1));
        self::assertSame(['[share.exact|%99.9]', '[share.exact|%0.1]'], array_slice(array_column($tiles(['allowed' => 999, 'blocked' => 1, 'total' => 1000]), 3), 1, 2));
        self::assertSame('[share.exact|%100]', $tiles(['allowed' => 5, 'total' => 5])[1][3]);
    }

    public function testViolationsAndAllowedDecisionsHaveAChartOfTheirOwn(): void
    {
        [$violations, $allowed] = self::presenter()->charts([new TrendPoint(3600, 7200, 900, 3, 1), new TrendPoint(7200, 10800, 40, 0, 0)], Period::Day, true);
        self::assertSame(['violations', '[chart.violations.hour]', 120, ['#4', '#2', '#0'], ''], [$violations['id'], $violations['title'], $violations['height'], $violations['ticks'], $violations['empty']]);
        self::assertSame('[chart.description|[chart.violations.hour]|[period.24h]|#4]', $violations['description']);
        self::assertSame([['blocked', 'sent'], []], array_map(static fn (array $slot): array => array_column($slot['segments'], 'series'), $violations['slots']));
        self::assertSame('[chart.violations.tooltip|@3600|#3|#1]', $violations['slots'][0]['tooltip']);
        self::assertSame([['series' => 'blocked', 'label' => '[tile.blocked]'], ['series' => 'sent', 'label' => '[tile.sent]']], $violations['legend']);
        self::assertSame(['allowed', '[chart.allowed.hour]', ['#1000', '#500', '#0'], ''], [$allowed['id'], $allowed['title'], $allowed['ticks'], $allowed['empty']]);
        self::assertSame('[chart.allowed.tooltip|@7200|#40]', $allowed['slots'][1]['tooltip']);
        self::assertSame([], $allowed['legend'], 'a single series is named by the title');
        // The clip lets the lower corners of the rounded end disappear below the column.
        foreach ($violations['slots'][0]['segments'] as $segment) {
            self::assertSame($segment['height'] + 4, $segment['clip']);
        }
    }

    public function testAnEmptyChartSaysWhy(): void
    {
        $empty = static fn (array $points, bool $recorded): array => array_column(self::presenter()->charts($points, Period::Week, $recorded), 'empty');
        self::assertSame(['[empty.violations]', ''], $empty([new TrendPoint(0, 86400, 5, 0, 0)], true));
        self::assertSame(['', '[empty.allowed]'], $empty([new TrendPoint(0, 86400, 0, 5, 0)], true));
        self::assertSame(['[chart.nothing]', '[chart.nothing]'], $empty([new TrendPoint(0, 86400, 0, 0, 0)], false));
    }

    public function testLabelsAreThinnedOutSoThatTheyDoNotTouch(): void
    {
        $labels = static function (int $points, Period $period): array {
            $trend = [];
            for ($index = 0; $index < $points; ++$index) {
                $trend[] = new TrendPoint(1000 + $index, 2000, 1, 0, 0);
            }

            return array_keys(array_filter(array_column(self::presenter()->charts($trend, $period, true)[0]['slots'], 'label')));
        };
        self::assertSame([0, 3, 6, 9, 12, 15, 18, 21], $labels(24, Period::Day));
        self::assertSame([0, 1, 2, 3, 4, 5, 6, 7], $labels(8, Period::Week));
        self::assertSame([0, 4, 8, 12, 16, 20, 24, 28], $labels(31, Period::Month));
        $point = [new TrendPoint(1000, 2000, 1, 0, 0)];
        self::assertSame('@clock1000', self::presenter()->charts($point, Period::Day, true)[0]['slots'][0]['label']);
        self::assertSame('@slot1000', self::presenter()->charts($point, Period::Week, true)[0]['slots'][0]['label']);
    }

    public function testColumnsThatMissSomethingSaySo(): void
    {
        $trend = [
            new TrendPoint(100, 200, 0, 0, 0, TrendPoint::COVERAGE_EXPIRED),
            new TrendPoint(200, 300, 1, 2, 0, TrendPoint::COVERAGE_PARTIAL),
            new TrendPoint(300, 400, 1, 0, 0),
        ];
        [$violations, $allowed] = self::presenter()->charts($trend, Period::Month, true);
        self::assertSame(['expired', 'partial', 'full'], array_column($violations['slots'], 'coverage'));
        self::assertSame(
            ['[chart.violations.tooltip|@100|#0|#0] ([chart.expired])', '[chart.violations.tooltip|@200|#2|#0] ([chart.partial|@200|@300])', '[chart.violations.tooltip|@300|#0|#0]'],
            array_column($violations['slots'], 'tooltip'),
        );
        self::assertSame(['blocked', 'sent', 'expired'], array_column($violations['legend'], 'series'));
        self::assertSame(['[chart.legend.expired]'], array_column($allowed['legend'], 'label'));
        // Which columns miss a part of their time stands below the chart, not only in a tooltip.
        self::assertSame('[chart.incomplete|[chart.span|@200|@300]]', $violations['note']);
        self::assertSame($violations['note'], $allowed['note']);
        $both = self::presenter()->charts([$trend[1], $trend[2], new TrendPoint(400, 450, 1, 0, 0, TrendPoint::COVERAGE_PARTIAL)], Period::Month, true);
        self::assertSame('[chart.incomplete|[chart.span|@200|@300], [chart.span|@400|@450]]', $both[0]['note']);
        self::assertSame('', self::presenter()->charts([$trend[2]], Period::Month, true)[0]['note']);

        $table = self::presenter()->trend($trend, Period::Month);
        self::assertSame(['[column.day]', '[column.allowed]', '[column.blocked]', '[column.sent]', '[column.total]'], array_column($table['columns'], 'label'));
        self::assertSame(
            [
                // Removed counters are no zeros.
                ['@day100', '[profile.notCountable]', '[profile.notCountable]', '[profile.notCountable]', '[profile.notCountable]'],
                ['@day200', '#1', '#2', '#0', '#3'],
                ['@day300', '#1', '#0', '#0', '#1'],
            ],
            array_map(static fn (array $row): array => array_column($row['cells'], 'text'), $table['rows']),
        );
        self::assertSame(['[chart.expired]', '[chart.partial|@200|@300]', ''], array_map(static fn (array $row): mixed => $row['cells'][0]['detail'], $table['rows']));
        self::assertSame('[column.hour]', self::presenter()->trend($trend, Period::Day)['columns'][0]['label']);
        // The first column names the rows, the others hold figures.
        self::assertSame([false, true, true, true, true], array_column($table['columns'], 'numeric'));
        self::assertSame([true, false, false, false, false], array_column($table['rows'][1]['cells'], 'header'));
    }

    public function testTheTotalsOfAllPeriodsNameTheRetentionPeriodThatCutsThem(): void
    {
        $totals = ModuleData::totals(['24h' => ['allowed' => 1, 'total' => 1], '7d' => ['allowed' => 1, 'blocked' => 2, 'wouldDeny' => 3, 'unverifiable' => 4, 'total' => 10]]);
        $table  = self::presenter()->totals($totals, 7);
        self::assertSame(
            [
                ['[period.24h]', '#1', '#0', '#0', '#0', '#1'],
                ['[period.7d]', '#1', '#2', '#3', '#4', '#10'],
                ['[totals.retained|[period.30d]|#7]', '#0', '#0', '#0', '#0', '#0'],
            ],
            array_map(static fn (array $row): array => array_column($row['cells'], 'text'), $table['rows']),
        );
        self::assertSame(['[column.period]', '[column.allowed]', '[column.blocked]', '[column.wouldDeny]', '[column.unverifiable]', '[column.total]'], array_column($table['columns'], 'label'));
        self::assertSame('[totals.retained|[period.7d]|#6]', self::presenter()->totals($totals, 6)['rows'][1]['cells'][0]['text']);
        self::assertSame('[totals.retained|[period.30d]|#29]', self::presenter()->totals($totals, 29)['rows'][2]['cells'][0]['text']);
        self::assertSame([false, true, true, true, true, true], array_column($table['columns'], 'numeric'));
        self::assertSame([true, false, false, false, false, false], array_column($table['rows'][0]['cells'], 'header'));
        // Periods without figures count nothing.
        self::assertSame(['[period.24h]', '#0', '#0', '#0', '#0', '#0'], array_column(self::presenter()->totals([], 30)['rows'][0]['cells'], 'text'));
    }

    private static function presenter(): ChartPresenter
    {
        $labels = new KeyLabels();

        return new ChartPresenter($labels, new Tables($labels, new RouteLinks(), new Wording($labels)));
    }
}
