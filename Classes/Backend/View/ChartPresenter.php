<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\TrendChart;
use Netresearch\NrHttpGuard\Analysis\TrendPoint;

/**
 * The figures of a period: tiles, two column charts and the tables behind them. Violations and
 * allowed decisions have a chart each, because one violation among thousands of allowed
 * decisions would not be visible on a common scale.
 *
 * @internal
 *
 * @phpstan-import-type Totals from \Netresearch\NrHttpGuard\Analysis\ControlCenter
 * @phpstan-import-type Table from Tables
 *
 * @phpstan-type Tile array{series:string,label:string,value:string,detail:string}
 * @phpstan-type Slot array{label:string,tooltip:string,coverage:string,segments:list<array{series:string,y:int,height:int,clip:int,end:bool}>}
 * @phpstan-type Chart array{id:string,title:string,description:string,height:int,ticks:list<string>,slots:list<Slot>,legend:list<array{series:string,label:string}>,note:string,empty:string}
 */
final readonly class ChartPresenter
{
    /** Height of the plot in pixels; the style sheet has the same value. */
    private const HEIGHT = 120;

    /** Columns with a label at most, so that the labels do not touch in a narrow window. */
    private const LABELS = 8;

    /** Radius of the rounded end of a column. */
    private const RADIUS = 4;

    public function __construct(private LabelsInterface $labels, private Tables $tables) {}

    /**
     * @param Totals $sum
     *
     * @return list<Tile>
     */
    public function tiles(array $sum): array
    {
        $sent = $sum['wouldDeny'] + $sum['unverifiable'];

        return [
            ['series' => '', 'label' => $this->labels->get('tile.total'), 'value' => $this->labels->number($sum['total']), 'detail' => $this->labels->get('tile.total.detail')],
            $this->tile(TrendChart::SERIES_ALLOWED, $sum['allowed'], $sum['total']),
            $this->tile(TrendChart::SERIES_BLOCKED, $sum['blocked'], $sum['total']),
            $this->tile(TrendChart::SERIES_SENT, $sent, $sum['total']),
        ];
    }

    /**
     * @param list<TrendPoint> $trend
     * @param bool             $recorded whether the period holds any decision
     *
     * @return list<Chart>
     */
    public function charts(array $trend, Period $period, bool $recorded): array
    {
        return [
            $this->chart('violations', [TrendChart::SERIES_BLOCKED, TrendChart::SERIES_SENT], $trend, $period, $recorded ? 'empty.violations' : 'chart.nothing'),
            $this->chart('allowed', [TrendChart::SERIES_ALLOWED], $trend, $period, $recorded ? 'empty.allowed' : 'chart.nothing'),
        ];
    }

    /**
     * The figures of the charts.
     *
     * @param list<TrendPoint> $trend
     *
     * @return Table
     */
    public function trend(array $trend, Period $period): array
    {
        $rows = [];
        foreach ($trend as $point) {
            // Removed counters are no zeros.
            $figure = fn (int $value): array => $point->coverage === TrendPoint::COVERAGE_EXPIRED
                ? $this->tables->figure($this->labels->get('profile.notCountable'))
                : $this->tables->number($value);
            $rows[] = $this->tables->row([
                $this->tables->time($point->start, detail: $this->coverage($point), header: true),
                $figure($point->allowed),
                $figure($point->blocked),
                $figure($point->sentAnyway),
                $figure($point->total()),
            ]);
        }

        return $this->tables->table('hg-trend', $this->labels->get('figures.title'), [
            $this->tables->column($period === Period::Day ? 'hour' : 'day'),
            $this->tables->column('allowed', true),
            $this->tables->column('blocked', true),
            $this->tables->column('sent', true),
            $this->tables->column('total', true),
        ], $rows);
    }

    /**
     * @param array<string,Totals> $totals
     *
     * @return Table
     */
    public function totals(array $totals, int $retentionDays): array
    {
        $rows = [];
        foreach (Period::cases() as $period) {
            $sum   = $totals[$period->value] ?? ['allowed' => 0, 'blocked' => 0, 'wouldDeny' => 0, 'unverifiable' => 0, 'total' => 0];
            $label = $this->labels->get('period.' . $period->value);
            // Every row is shown whatever period is selected: a row cut by the retention period says so itself.
            if ($period->hours() > $retentionDays * 24) {
                $label = $this->labels->format('totals.retained', [$label, $this->labels->number($retentionDays)]);
            }
            $rows[] = $this->tables->row([
                $this->tables->text($label, '', true),
                $this->tables->number($sum['allowed']),
                $this->tables->number($sum['blocked']),
                $this->tables->number($sum['wouldDeny']),
                $this->tables->number($sum['unverifiable']),
                $this->tables->number($sum['total']),
            ]);
        }

        return $this->tables->table('hg-totals', $this->labels->get('totals.title'), [
            $this->tables->column('period'),
            $this->tables->column('allowed', true),
            $this->tables->column('blocked', true),
            $this->tables->column('wouldDeny', true),
            $this->tables->column('unverifiable', true),
            $this->tables->column('total', true),
        ], $rows);
    }

    /** @return Tile */
    private function tile(string $series, int $part, int $total): array
    {
        return ['series' => $series, 'label' => $this->labels->get('tile.' . $series), 'value' => $this->labels->number($part), 'detail' => $this->share($part, $total)];
    }

    /** A share that rounding would turn into nothing or into everything is stated as such. */
    private function share(int $part, int $total): string
    {
        if ($total === 0) {
            return '';
        }
        $percentage = $part * 100 / $total;

        return match (true) {
            $part > 0 && $percentage < 0.1       => $this->labels->format('share.less', [$this->labels->percent(0.1)]),
            $part < $total && $percentage > 99.9 => $this->labels->format('share.more', [$this->labels->percent(99.9)]),
            default                              => $this->labels->format('share.exact', [$this->labels->percent($percentage)]),
        };
    }

    /**
     * @param 'allowed'|'violations'     $id
     * @param list<TrendChart::SERIES_*> $series
     * @param list<TrendPoint>           $trend
     *
     * @return Chart
     */
    private function chart(string $id, array $series, array $trend, Period $period, string $empty): array
    {
        $unit    = $period === Period::Day ? 'hour' : 'day';
        $chart   = TrendChart::build($trend, $series, self::HEIGHT);
        $title   = $this->labels->get('chart.' . $id . '.' . $unit);
        $step    = (int) ceil(count($trend) / self::LABELS);
        $slots   = [];
        $partial = [];
        $expired = false;
        $highest = 0;
        foreach ($trend as $index => $point) {
            $highest = max($highest, $id === 'allowed' ? $point->allowed : $point->violations());
            $expired = $expired || $point->coverage === TrendPoint::COVERAGE_EXPIRED;
            if ($point->coverage === TrendPoint::COVERAGE_PARTIAL) {
                $partial[] = $this->labels->format('chart.span', [$this->labels->time($point->start), $this->labels->time($point->until)]);
            }
            $segments = [];
            foreach ($chart['columns'][$index] ?? [] as $segment) {
                // The end of a column is a rounded rectangle whose lower corners are cut off.
                $segments[] = $segment + ['clip' => $segment['height'] + self::RADIUS];
            }
            $slots[] = [
                'label'    => $index % $step === 0 ? $this->labels->slot($point->start, $period !== Period::Day) : '',
                'tooltip'  => $this->tooltip($id, $point),
                'coverage' => $point->coverage,
                'segments' => $segments,
            ];
        }

        return [
            'id'          => $id,
            'title'       => $title,
            'description' => $this->labels->format('chart.description', [$title, $this->labels->get('period.' . $period->value), $this->labels->number($highest)]),
            'height'      => $chart['height'],
            'ticks'       => array_map($this->labels->number(...), [$chart['maximum'], intdiv($chart['maximum'], 2), 0]),
            'slots'       => $slots,
            'legend'      => $this->legend($id, $series, $expired),
            'note'        => $partial === [] ? '' : $this->labels->format('chart.incomplete', [implode(', ', $partial)]),
            'empty'       => $highest === 0 ? $this->labels->get($empty) : '',
        ];
    }

    /**
     * One series needs no entry, its name is the title of the chart.
     *
     * @param list<string> $series
     * @param bool         $expired whether some days lie before the retention period
     *
     * @return list<array{series:string,label:string}>
     */
    private function legend(string $id, array $series, bool $expired): array
    {
        $legend = [];
        foreach ($id === 'violations' ? $series : [] as $name) {
            $legend[] = ['series' => $name, 'label' => $this->labels->get('tile.' . $name)];
        }
        if ($expired) {
            $legend[] = ['series' => TrendPoint::COVERAGE_EXPIRED, 'label' => $this->labels->get('chart.legend.expired')];
        }

        return $legend;
    }

    private function tooltip(string $id, TrendPoint $point): string
    {
        $time = $this->labels->time($point->start);
        $text = $id === 'allowed'
            ? $this->labels->format('chart.allowed.tooltip', [$time, $this->labels->number($point->allowed)])
            : $this->labels->format('chart.violations.tooltip', [$time, $this->labels->number($point->blocked), $this->labels->number($point->sentAnyway)]);
        $note = $this->coverage($point);

        return $text . ($note === '' ? '' : ' (' . $note . ')');
    }

    /** What a column misses, or an empty string when it covers its whole hour or day. */
    private function coverage(TrendPoint $point): string
    {
        return match ($point->coverage) {
            TrendPoint::COVERAGE_PARTIAL => $this->labels->format('chart.partial', [$this->labels->time($point->start), $this->labels->time($point->until)]),
            TrendPoint::COVERAGE_EXPIRED => $this->labels->get('chart.expired'),
            default                      => '',
        };
    }
}
